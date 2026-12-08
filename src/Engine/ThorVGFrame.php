<?php

namespace Jovian\Rendering\ThorVG\Engine;

use Throwable;
use Tvg_Canvas;
use Tvg_Region;
use Surface\Graphics\DrawList;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Engines\EngineCapability;

/**
 * One frame's memory and the ThorVG canvases that draw into it, each with the scene it keeps. ThorVG fixes how a
 * canvas draws when the canvas is made, so a frame has two:
 *
 * - one made with ThorVG's default option, which clears and redraws only the regions that changed and answers them.
 *   It draws a request whose frame holds nothing, cleared and whole, and one whose frame holds its last draw.
 * - one made with no options, made the first time it is needed, which draws every paint over what the memory holds
 *   and clears nothing. It draws a request whose frame holds a backdrop.
 *
 * A paint belongs to the canvas that first draws it, so each canvas keeps a scene of its own, made of duplicates of
 * the same compiled pictures.
 *
 * The first canvas redraws only what changed when the frame's own record says the last request drawn into this
 * memory was a draw of that canvas that finished; otherwise it draws whole. A request a throw ended, or a ThorVG call
 * refused, drops the scene of the canvas that drew it, so the next request builds it again and draws whole.
 *
 * A frame keeps the images' pixels each scene borrows, and lets them go after the paints made from them: once a walk has
 * taken those paints out of the scene, and at the frame's end once the scene is off its canvas, which can outlive the
 * frame as the owner of the memory it gave.
 *
 * The width and height are pixels, and the scale is how many pixels one drawing unit covers: it is the transform of
 * each scene's root.
 */
class ThorVGFrame implements Frame
{
    protected ?PixelMemory $memory;

    protected ?Tvg_Canvas $partial;

    protected ?ThorVGNode $partialRoot;

    protected ?Tvg_Canvas $over = null;

    protected ?ThorVGNode $overRoot = null;

    /** @var array<int, ThorVGPixels> the images' pixels the partial canvas's scene borrows */
    protected array $partialPixels = [];

    /** @var array<int, ThorVGPixels> the images' pixels the other canvas's scene borrows */
    protected array $overPixels = [];

    /** Whether the last request drawn into this memory was a finished draw of the partial canvas. */
    protected bool $holdsPartial = false;

    protected readonly int $colorspace;

    protected readonly int $width;

    protected readonly int $height;

    /** @param PixelMemory $memory the frame's memory, which it gives as it is */
    protected function __construct(
        protected readonly ThorVGEngine $engine,
        Tvg_Canvas $partial,
        PixelMemory $memory,
        protected readonly float $scale,
    ) {
        $this->partial = $partial;
        $this->memory = $memory;
        $this->width = $memory->width;
        $this->height = $memory->height;
        $this->colorspace = $memory->format->equals(FormatSpec::rgba8Premultiplied()) ? TVG_COLORSPACE_ABGR8888 : TVG_COLORSPACE_ARGB8888;
        $this->partialRoot = $this->root($partial);
    }

    /**
     * A frame in memory of its own: a target ext-thorvg allocates for the partial canvas, zeroed to transparent black,
     * outside PHP's memory_limit. The PixelMemory it gives keeps that canvas as its owner; its address is valid until
     * the canvas is freed or its target replaced. Its colorspace is the one of $format.
     *
     * @throws EngineException When ThorVG makes no frame in $format, or the frame cannot be made.
     */
    public static function own(ThorVGEngine $engine, int $width, int $height, float $scale, FormatSpec $format): static
    {
        $colorspace = self::colorspace($format);
        if($width < 1 || $height < 1)
        {
            throw new EngineException("ThorVG cannot make a {$width}x{$height} frame: each side is at least 1.");
        }
        $canvas = self::canvas(TVG_ENGINE_OPTION_DEFAULT);
        ThorVGEngine::checked(tvg_swcanvas_alloc_target($canvas, $width, $width, $height, $colorspace), 'tvg_swcanvas_alloc_target');
        $memory = new PixelMemory(tvg_swcanvas_get_target_address($canvas), $width, $height, $width * 4, $format, $canvas);

        return new static($engine, $canvas, $memory, $scale);
    }

    /**
     * ThorVG's colorspace for a frame of its own in $format.
     *
     * @throws EngineException When ThorVG makes no frame in $format.
     */
    private static function colorspace(FormatSpec $format): int
    {
        if($format->equals(FormatSpec::bgra8Premultiplied()))
        {
            return TVG_COLORSPACE_ARGB8888;
        }
        if($format->equals(FormatSpec::rgba8Premultiplied()))
        {
            return TVG_COLORSPACE_ABGR8888;
        }

        throw new EngineException("ThorVG makes no frame in {$format->describe()}.");
    }

    /** A frame in the memory a surface lent; the PixelMemory is kept with it, and so is its owner. */
    public static function lent(ThorVGEngine $engine, PixelMemory $memory, float $scale): static
    {
        $canvas = self::canvas(TVG_ENGINE_OPTION_DEFAULT);
        $frame = new static($engine, $canvas, $memory, $scale);
        $frame->target($canvas);

        return $frame;
    }

    public function size(): array
    {
        return [$this->width, $this->height];
    }

    public function scale(): float
    {
        return $this->scale;
    }

    public function gives(): array
    {
        return [PixelMemory::class];
    }

    public function give(string $form): PixelMemory
    {
        $memory = $this->kept();
        $form === PixelMemory::class || throw EngineException::formNotGiven($form, $this->gives());

        return $memory;
    }

    /**
     * Draws $lists in order, the first under the rest, as $holds says the memory is.
     *
     * @param list<DrawList> $lists
     * @return array{list<array{int, int, int, int}>, list<EngineCapability>} the regions changed and what the lists used that ThorVG lacks
     */
    public function draw(array $lists, FrameHolds $holds): array
    {
        $this->kept();
        $whole = [[0, 0, $this->width, $this->height]];
        $trusted = $this->holdsPartial;
        $this->holdsPartial = false;

        if($holds === FrameHolds::BACKDROP)
        {
            if(is_null($this->over))
            {
                $this->over = self::canvas(TVG_ENGINE_OPTION_NONE);
                $this->target($this->over);
                $this->overRoot = $this->root($this->over);
            }
            try {
                $walker = $this->walk($this->overRoot, $lists);
                $this->overPixels = $walker->pixels();
                $this->render($this->over, false);
            } catch (Throwable $thrown) {
                $this->overRoot = $this->drop($this->over, $this->overRoot);
                throw $thrown;
            }

            return [$whole, $walker->missed()];
        }

        try {
            $walker = $this->walk($this->partialRoot, $lists);
            $this->partialPixels = $walker->pixels();
            $full = $holds !== FrameHolds::LAST_DRAW || ! $trusted || $walker->clipChanged();
            $changed = $this->render($this->partial, $full);
        } catch (Throwable $thrown) {
            $this->partialRoot = $this->drop($this->partial, $this->partialRoot);
            throw $thrown;
        }
        $this->holdsPartial = true;

        return [$full ? $whole : $changed, $walker->missed()];
    }

    /**
     * Takes each scene off its canvas, then lets the canvases and the images' pixels go. The memory lives on only while
     * a PixelMemory that was given holds it.
     */
    public function release(): void
    {
        if(! is_null($this->memory))
        {
            foreach([[$this->partial, $this->partialRoot], [$this->over, $this->overRoot]] as [$canvas, $root])
            {
                if(! is_null($canvas) && ! is_null($root))
                {
                    tvg_canvas_remove($canvas, $root->paint);
                }
            }
            unset($canvas, $root);
            $this->partialRoot = null;
            $this->overRoot = null;
            $this->partialPixels = [];
            $this->overPixels = [];
            $this->memory = null;
            $this->partial = null;
            $this->over = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }

    protected function kept(): PixelMemory
    {
        return $this->memory ?? throw new EngineException('This frame was released.');
    }

    /** @param list<DrawList> $lists */
    protected function walk(?ThorVGNode $root, array $lists): ThorVGWalker
    {
        $root ?? throw new EngineException('This frame was released.');
        $walker = new ThorVGWalker($root, $this->engine->kept, $this->scale, $this->colorspace);
        foreach($lists as $list)
        {
            $list->read($walker);
        }
        $walker->finish();
        $this->engine->reportRefused($walker->refused());

        return $walker;
    }

    /**
     * Updates and draws the canvas's scene, and answers the regions ThorVG redrew, read before the canvas is synced.
     * The canvas is synced whatever happens, so a throw leaves it ready for the next request.
     *
     * @return list<array{int, int, int, int}>
     */
    protected function render(?Tvg_Canvas $canvas, bool $clear): array
    {
        $canvas ?? throw new EngineException('This frame was released.');
        try {
            ThorVGEngine::checked(tvg_canvas_update($canvas), 'tvg_canvas_update');
            ThorVGEngine::checked(tvg_canvas_draw($canvas, $clear), 'tvg_canvas_draw');
            $count = tvg_canvas_get_dirty_regions_cnt($canvas);
            $regions = [];
            if($count > 0)
            {
                ThorVGEngine::checked(tvg_canvas_get_dirty_regions($canvas, $regions, $count), 'tvg_canvas_get_dirty_regions');
            }
        } finally {
            ThorVGEngine::checked(tvg_canvas_sync($canvas), 'tvg_canvas_sync');
        }

        return array_map(fn (Tvg_Region $r) => [$r->xMin, $r->yMin, $r->xMax - $r->xMin, $r->yMax - $r->yMin], $regions);
    }

    /** Puts the frame's memory under $canvas. */
    protected function target(Tvg_Canvas $canvas): void
    {
        $memory = $this->kept();
        ThorVGEngine::checked(tvg_swcanvas_set_target($canvas, $memory->address, intdiv($memory->stride, 4), $memory->width, $memory->height, $this->colorspace), 'tvg_swcanvas_set_target');
    }

    /** A new root on $canvas, carrying the frame's scale. */
    protected function root(Tvg_Canvas $canvas): ThorVGNode
    {
        $scene = ThorVGCompiler::made(tvg_scene_new(), 'tvg_scene_new');
        ThorVGEngine::checked(tvg_paint_scale($scene, $this->scale), 'tvg_paint_scale');
        ThorVGEngine::checked(tvg_canvas_add($canvas, $scene), 'tvg_canvas_add');

        return new ThorVGNode(null, $scene, $scene);
    }

    /** The scene of $canvas dropped and a new, empty one in its place. */
    protected function drop(?Tvg_Canvas $canvas, ?ThorVGNode $root): ThorVGNode
    {
        if(is_null($canvas) || is_null($root))
        {
            throw new EngineException('This frame was released.');
        }
        ThorVGEngine::checked(tvg_canvas_remove($canvas, $root->paint), 'tvg_canvas_remove');

        return $this->root($canvas);
    }

    protected static function canvas(int $option): Tvg_Canvas
    {
        return tvg_swcanvas_create($option) ?? throw new EngineException('ThorVG made no canvas in tvg_swcanvas_create().');
    }
}
