<?php

namespace Jovian\Rendering\ThorVG\Engine;

use WeakMap;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\Engines\FrameResponse;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\GlyphEngine;
use Surface\Contracts\Engines\ImageEngine;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Engines\RenderingEngineAdapter;
use Surface\Contracts\Engines\DrawingSurface;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Images\ImageException;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\ImageCapability;

/**
 * ThorVG as an engine: it keeps a scene of its own for each frame and draws into premultiplied memory, its own or
 * memory a surface lends it. A request whose frame holds its last draw is drawn by changing only what differs, and
 * ThorVG answers the regions it redrew.
 */
class ThorVGEngine extends RenderingEngineAdapter implements GlyphEngine, ImageEngine
{
    /** @var WeakMap<Picture, ThorVGPicture> each picture compiled, for as long as the picture lives */
    public readonly WeakMap $kept;

    /** @param int $threads ThorVG's worker threads; 0 draws on the calling thread. */
    public function __construct(int $threads = 0)
    {
        $this->validateInstallation();
        $threads >= 0 || throw new EngineException("ThorVG's thread count is 0 or more, got {$threads}.");
        self::checked(tvg_engine_init($threads), 'tvg_engine_init');
        $this->kept = new WeakMap();
    }

    public function name(): string
    {
        return 'thorvg';
    }

    /**
     * ThorVG's path has no quadratic command: its commands are move, line, cubic and close.
     *
     * @see https://github.com/thorvg/thorvg/blob/v1.1.3/inc/thorvg.h
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::CLIP_TO_PATH, Capability::GROUP_OPACITY, Capability::GRADIENT_SPREAD,
            Capability::STROKE_DASHES, Capability::STROKE_MITER_LIMIT, Capability::GRADIENT_HARD_STOPS,
            Capability::GRADIENT_UNLIMITED_STOPS => true,
            Capability::QUADRATIC_SEGMENTS => false,
        };
    }

    public function supportsGlyphs(GlyphCapability $capability): bool
    {
        return match ($capability) {
            GlyphCapability::RUNS, GlyphCapability::MASKS => true,
        };
    }

    public function supportsImages(ImageCapability $capability): bool
    {
        return match ($capability) {
            ImageCapability::IMAGES, ImageCapability::TRANSFORMS, ImageCapability::SIZE, ImageCapability::SAMPLING => true,
        };
    }

    public function gives(): array
    {
        return [PixelMemory::class];
    }

    public function takes(): array
    {
        return [PixelMemory::class];
    }

    public function draws(): array
    {
        return [FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Premultiplied()];
    }

    public function makes(): array
    {
        return [FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Premultiplied()];
    }

    /**
     * A frame in the PixelMemory the surface lends, or, when it lends no PixelMemory, in memory of its own at the
     * surface's size. Lent memory is taken in a format ThorVG keeps its content in, at the surface's size, in rows it
     * can address.
     */
    public function frame(DrawingSurface $surface): ThorVGFrame
    {
        [$width, $height] = $surface->size();
        if(in_array(PixelMemory::class, $surface->lends(), true))
        {
            return ThorVGFrame::lent($this, $this->lent($surface->lend(PixelMemory::class), $width, $height), $surface->scale());
        }

        return ThorVGFrame::own($this, $width, $height, $surface->scale(), $this->made($surface));
    }

    public function execute(FrameRequest $request): FrameResponse
    {
        $frame = $request->frame;
        if(! $frame instanceof ThorVGFrame)
        {
            throw new EngineException('The thorvg engine draws only into its own frames; it was handed a '.$frame::class.'.');
        }

        [$changed, $missed] = $frame->draw($request->lists, $request->holds);
        foreach($missed as $capability)
        {
            $this->missed($capability);
        }

        return new FrameResponse($frame, FrameOutcome::DRAWN, $changed, $missed);
    }

    /**
     * Reports each image left out because its pixels could not be had.
     *
     * @param list<ImageException> $refused
     */
    public function reportRefused(array $refused): void
    {
        foreach($refused as $failure)
        {
            $this->report("The thorvg engine leaves out an image: {$failure->getMessage()}", $failure);
        }
    }

    /**
     * Throws unless ThorVG answered success.
     *
     * @throws EngineException
     */
    public static function checked(int $result, string $call): void
    {
        if($result !== TVG_RESULT_SUCCESS)
        {
            throw new EngineException("ThorVG refused {$call}(): result {$result}.");
        }
    }

    protected function validateInstallation(): void
    {
        if(! function_exists('tvg_shape_append_segments') || ! function_exists('tvg_swcanvas_alloc_target'))
        {
            throw new EngineException("Missing ext-thorvg with tvg_shape_append_segments() and tvg_swcanvas_alloc_target(): install it using 'pie install php-io-extensions/thorvg'");
        }
    }

    /** Whether $format is one draws() names, compared as formats are. */
    private function drawsInto(FormatSpec $format): bool
    {
        foreach($this->draws() as $drawn)
        {
            if($format->equals($drawn))
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The lent memory, refused unless ThorVG can keep its content in it as it is. ThorVG draws premultiplied in either
     * byte order; into straight memory it draws premultiplied and then turns the whole memory straight after every
     * draw, so content it does not redraw is made straight again each time.
     */
    private function lent(object $memory, int $width, int $height): PixelMemory
    {
        if(! $memory instanceof PixelMemory)
        {
            throw new EngineException('The surface lent a '.$memory::class.' as '.PixelMemory::class.'.');
        }
        if($memory->width !== $width || $memory->height !== $height)
        {
            throw new EngineException("The surface is {$width}x{$height} and lends memory of {$memory->width}x{$memory->height}.");
        }
        if(! $this->drawsInto($memory->format))
        {
            $formats = implode(' or ', array_map(static fn (FormatSpec $format): string => $format->describe(), $this->draws()));
            throw new EngineException("ThorVG draws into memory in {$formats}; the surface lends memory in {$memory->format->describe()}.");
        }
        if($memory->stride < $width * 4 || $memory->stride % 4 !== 0 || $memory->address === 0 || $memory->address % 4 !== 0)
        {
            throw new EngineException("ThorVG draws into rows of 4-byte pixels at a non-zero, 4-byte aligned address, each row at least {$width} pixels; the surface lends a stride of {$memory->stride} at address {$memory->address}.");
        }

        return $memory;
    }

    /** The format of a frame of its own on $surface: the first of the surface's formats() it makes, else the first it makes. */
    private function made(DrawingSurface $surface): FormatSpec
    {
        $makes = $this->makes();
        foreach($surface->formats() as $wanted)
        {
            foreach($makes as $format)
            {
                if($format->equals($wanted))
                {
                    return $format;
                }
            }
        }

        return $makes[0];
    }
}
