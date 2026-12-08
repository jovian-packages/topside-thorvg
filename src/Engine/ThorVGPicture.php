<?php

namespace Jovian\Rendering\ThorVG\Engine;

use Tvg_Paint;
use Tvg_Matrix;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;

/**
 * A picture made ready for ThorVG: a scene that is never added to a canvas, which each place the picture is drawn
 * duplicates, and what the picture used that ThorVG lacks.
 *
 * Pictures that carry glyph masks keep one compiled blueprint per frame scale, and pictures that carry images one per
 * frame colorspace, so the same Picture can be drawn on different frames while engine()->kept[$picture] stays one
 * object. Each instantiated node wraps every mask
 * run in a shiftable slot scene so fractional group offsets snap to whole device pixels without recompiling the picture.
 */
class ThorVGPicture
{
    /**
     * @var array<string, array{specs: list<array{transform: ?Tvg_Matrix, clip: ?Tvg_Paint, paint: Tvg_Paint, children: list<mixed>, hasMask: bool}>, missed: array<string, EngineCapability>}>
     */
    protected array $variants = [];

    /**
     * @param array<string, EngineCapability> $missed by the capability's value
     * @param array<string, ImageException> $refused why each image left out had no pixels, by its message
     * @param list<array{transform: ?Tvg_Matrix, clip: ?Tvg_Paint, paint: Tvg_Paint, children: list<mixed>, hasMask: bool}>|null $specs
     * @param list<ThorVGPixels> $pixels
     */
    public function __construct(
        public readonly Tvg_Paint $template,
        public readonly array $missed,
        protected array $refused,
        public readonly bool $hasMasks,
        public readonly bool $hasImages,
        float $scale,
        int $colorspace,
        ?array $specs,
        array $pixels,
    ) {
        if(! is_null($specs))
        {
            $key = $this->key($scale, $colorspace);
            $this->variants[$key] = ['specs' => $specs, 'missed' => $missed];
            $this->pixels[$key] = $pixels;
        }
    }

    /**
     * The images' pixels each variant borrows. Declared after every property that holds a paint, so that PHP lets them
     * go after the paints made from them.
     *
     * @var array<string, list<ThorVGPixels>>
     */
    protected array $pixels = [];

    /**
     * What the picture used at $scale in $colorspace that ThorVG lacks.
     *
     * @return array<string, EngineCapability>
     */
    public function missedFor(Picture $picture, float $scale, int $colorspace): array
    {
        if(! $this->hasMasks && ! $this->hasImages)
        {
            return $this->missed;
        }

        return $this->variant($picture, $scale, $colorspace)['missed'];
    }

    /**
     * Why each image left out had no pixels, answered once.
     *
     * @return list<ImageException>
     */
    public function takeRefused(): array
    {
        $refused = array_values($this->refused);
        $this->refused = [];

        return $refused;
    }

    /**
     * The images' pixels that what instantiate() answers borrows. Whatever keeps that scene keeps them until after it
     * is freed.
     *
     * @return list<ThorVGPixels>
     */
    public function pixelsFor(Picture $picture, float $scale, int $colorspace): array
    {
        if(! $this->hasImages)
        {
            return [];
        }
        $this->variant($picture, $scale, $colorspace);

        return $this->pixels[$this->key($scale, $colorspace)];
    }

    /**
     * Instantiates one ThorVG scene for $picture at $scale in $colorspace along with its shiftable mask slot scenes.
     *
     * @return array{Tvg_Paint, list<array{Tvg_Paint, bool, float, float}>}
     */
    public function instantiate(Picture $picture, float $scale, int $colorspace): array
    {
        if(! $this->hasMasks && ! $this->hasImages)
        {
            return [ThorVGCompiler::made(tvg_paint_duplicate($this->template), 'tvg_paint_duplicate'), []];
        }

        $specs = $this->variant($picture, $scale, $colorspace)['specs'];
        $slots = [];
        $scene = $this->buildScene($specs, 0, $slots);

        return [$scene, $slots];
    }

    /**
     * @return array{specs: list<array{transform: ?Tvg_Matrix, clip: ?Tvg_Paint, paint: Tvg_Paint, children: list<mixed>, hasMask: bool}>, missed: array<string, EngineCapability>}
     */
    protected function variant(Picture $picture, float $scale, int $colorspace): array
    {
        $key = $this->key($scale, $colorspace);
        if(! isset($this->variants[$key]))
        {
            ['specs' => $specs, 'missed' => $missed, 'refused' => $refused, 'pixels' => $pixels] = ThorVGCompiler::compileVariant($picture, $scale, $colorspace);
            $this->variants[$key] = ['specs' => $specs, 'missed' => $missed];
            $this->refused += $refused;
            $this->pixels[$key] = $pixels;
        }

        return $this->variants[$key];
    }

    /** A variant's key: the scale when the picture holds masks, the colorspace when it holds images. */
    protected function key(float $scale, int $colorspace): string
    {
        return ($this->hasMasks ? sprintf('%.17g', $scale) : '').':'.($this->hasImages ? $colorspace : '');
    }

    /**
     * @param list<array{transform: ?Tvg_Matrix, clip: ?Tvg_Paint, paint: Tvg_Paint, children: list<mixed>, hasMask: bool}> $specs
     * @param list<array{Tvg_Paint, bool, float, float}> $slots
     */
    protected function buildScene(array $specs, int $id, array &$slots): Tvg_Paint
    {
        $spec = $specs[$id];
        if(! $spec['hasMask'])
        {
            return ThorVGCompiler::made(tvg_paint_duplicate($spec['paint']), 'tvg_paint_duplicate');
        }

        $scene = ThorVGCompiler::made(tvg_scene_new(), 'tvg_scene_new');
        if(! is_null($spec['transform']))
        {
            ThorVGEngine::checked(tvg_paint_set_transform($scene, $spec['transform']), 'tvg_paint_set_transform');
        }
        if(! is_null($spec['clip']))
        {
            $clip = ThorVGCompiler::made(tvg_paint_duplicate($spec['clip']), 'tvg_paint_duplicate');
            ThorVGEngine::checked(tvg_paint_set_clip($scene, $clip), 'tvg_paint_set_clip');
        }

        foreach($spec['children'] as $child)
        {
            if($child instanceof Tvg_Paint)
            {
                $dup = ThorVGCompiler::made(tvg_paint_duplicate($child), 'tvg_paint_duplicate');
                ThorVGEngine::checked(tvg_scene_add($scene, $dup), 'tvg_scene_add');
            }
            elseif($child[0] === 'scene')
            {
                ThorVGEngine::checked(tvg_scene_add($scene, $this->buildScene($specs, $child[1], $slots)), 'tvg_scene_add');
            }
            else
            {
                [, $fill, $pureLocal, $localTx, $localTy] = $child;
                $slot = ThorVGCompiler::made(tvg_scene_new(), 'tvg_scene_new');
                $dup = ThorVGCompiler::made(tvg_paint_duplicate($fill), 'tvg_paint_duplicate');
                ThorVGEngine::checked(tvg_scene_add($slot, $dup), 'tvg_scene_add');
                ThorVGEngine::checked(tvg_scene_add($scene, $slot), 'tvg_scene_add');
                $slots[] = [$slot, $pureLocal, $localTx, $localTy];
            }
        }

        return $scene;
    }
}
