<?php

namespace Jovian\Rendering\ThorVG\Engine;

use Tvg_Paint;
use Tvg_Matrix;
use Tvg_Gradient;
use Tvg_Color_Stop;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\NutsAndBolts\Image;
use Surface\Contracts\NutsAndBolts\Paint;
use Surface\Contracts\NutsAndBolts\Matrix;
use Surface\Contracts\Graphics\GlyphReader;
use Surface\Contracts\Graphics\ImageReader;
use Surface\Contracts\NutsAndBolts\Outline;
use Surface\Contracts\NutsAndBolts\FillRule;
use Surface\Contracts\NutsAndBolts\GlyphRun;
use Surface\Contracts\Typography\MaskDepth;
use Surface\Contracts\NutsAndBolts\StrokeCap;
use Surface\Contracts\Graphics\PictureReader;
use Surface\Contracts\NutsAndBolts\SolidPaint;
use Surface\Contracts\NutsAndBolts\StrokeJoin;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\NutsAndBolts\StrokeStyle;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\ImageCapability;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;
use Surface\Contracts\NutsAndBolts\ImageSampling;
use Surface\Contracts\NutsAndBolts\GradientPaint;
use Surface\Contracts\NutsAndBolts\GradientSpread;

/**
 * Reads one picture into a ThorVG scene: each fill and each stroke is a shape whose path is filled from the outline's
 * memory in one call, a transform or a clip opens a scene that holds what follows until the restore of its save, and a
 * clip is the inside of its path by the non-zero rule.
 *
 * A glyph run whose outline holds no quadratics is filled as a vector shape; a run whose outline holds quadratics or
 * whose face carries no outlines is drawn through a four-byte coverage mask attached with TVG_MASK_METHOD_ALPHA to a
 * rectangle carrying the run's solid or gradient paint, without reporting QUADRATIC_SEGMENTS. A mask whose row stride
 * is not width * 4 cannot be loaded by tvg_picture_load_raw() and is left out and reported under GlyphCapability::MASKS.
 *
 * An image, or a part of one, is a picture over its pixels where they lie, premultiplied in the byte order of the frame:
 * ThorVG turns pixels in any other form to that one in their own memory (tvgSwRenderer.cpp 198-202).
 *
 * What ThorVG lacks is left out: a fill or stroke whose path holds a quadratic, and a clip whose path holds one, with
 * everything drawn under it until its restore.
 */
class ThorVGCompiler implements PictureReader, GlyphReader, ImageReader
{
    /** @var list<array{Tvg_Paint, int}> the scenes open, each with its index in $specs; what is drawn goes into the last */
    protected array $open;

    /**
     * Blueprint of the scene tree built during compilation. When the picture carries no glyph masks or images, $scene
     * alone is kept; when it carries masks, $specs lets ThorVGPicture instantiate a node with per-mask shiftable slot scenes so
     * group fractional snapping never recompiles the picture.
     *
     * @var list<array{transform: ?Tvg_Matrix, clip: ?Tvg_Paint, paint: Tvg_Paint, children: list<Tvg_Paint|array{0: 'scene', 1: int}|array{0: 'mask', 1: Tvg_Paint, 2: bool, 3: float, 4: float}>, hasMask: bool}>
     */
    protected array $specs;

    /** @var array{float, float, float, float, float, float} current picture-local affine matrix */
    protected array $local = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var list<array{int, array{float, float, float, float, float, float}}> for each save open, how many scenes were open and the local matrix when it was made */
    protected array $saves = [];

    /** The number of saves open when a clip was left out; null while drawing. */
    protected ?int $leftOutAt = null;

    /** @var array<string, EngineCapability> */
    protected array $missed = [];

    /** @var array<string, ImageException> why each image left out had no pixels, by its message */
    protected array $refused = [];

    protected bool $hasMasks = false;

    protected bool $hasImages = false;

    /** @var list<ThorVGPixels> the images' pixels the scene borrows */
    protected array $pixels = [];

    protected function __construct(
        protected readonly Tvg_Paint $scene,
        protected readonly float $scale,
        protected readonly int $colorspace,
    ) {
        $this->specs = [[
            'transform' => null,
            'clip' => null,
            'paint' => $scene,
            'children' => [],
            'hasMask' => false,
        ]];
        $this->open = [[$scene, 0]];
    }

    /** @param int $colorspace of the frame: TVG_COLORSPACE_ARGB8888 or TVG_COLORSPACE_ABGR8888 */
    public static function compile(Picture $picture, float $scale, int $colorspace): ThorVGPicture
    {
        $compiler = new static(self::made(tvg_scene_new(), 'tvg_scene_new'), $scale, $colorspace);
        $picture->replay($compiler);

        return new ThorVGPicture(
            $compiler->scene,
            $compiler->missed,
            $compiler->refused,
            $compiler->hasMasks,
            $compiler->hasImages,
            $scale,
            $colorspace,
            $compiler->hasMasks || $compiler->hasImages ? $compiler->specs : null,
            $compiler->pixels,
        );
    }

    /**
     * Compiles a picture that holds masks or images for another frame scale or colorspace.
     *
     * @return array{specs: list<array{transform: ?Tvg_Matrix, clip: ?Tvg_Paint, paint: Tvg_Paint, children: list<mixed>, hasMask: bool}>, missed: array<string, EngineCapability>, refused: array<string, ImageException>, pixels: list<ThorVGPixels>}
     */
    public static function compileVariant(Picture $picture, float $scale, int $colorspace): array
    {
        $compiler = new static(self::made(tvg_scene_new(), 'tvg_scene_new'), $scale, $colorspace);
        $picture->replay($compiler);

        return ['specs' => $compiler->specs, 'missed' => $compiler->missed, 'refused' => $compiler->refused, 'pixels' => $compiler->pixels];
    }

    public function fill(Outline $outline, Paint $paint, FillRule $rule): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        $shape = $this->shape($outline);
        if(is_null($shape))
        {
            return;
        }
        $this->fillShape($shape, $paint, $rule);
        $this->add($shape);
    }

    public function stroke(Outline $outline, Paint $paint, StrokeStyle $stroke): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        $shape = $this->shape($outline);
        if(is_null($shape))
        {
            return;
        }
        ThorVGEngine::checked(tvg_shape_set_stroke_width($shape, $stroke->width()), 'tvg_shape_set_stroke_width');
        ThorVGEngine::checked(tvg_shape_set_stroke_cap($shape, match ($stroke->cap()) {
            StrokeCap::BUTT => TVG_STROKE_CAP_BUTT,
            StrokeCap::ROUND => TVG_STROKE_CAP_ROUND,
            StrokeCap::SQUARE => TVG_STROKE_CAP_SQUARE,
        }), 'tvg_shape_set_stroke_cap');
        // ThorVG's miter is cut to a bevel past the limit, which is topside's MITER
        ThorVGEngine::checked(tvg_shape_set_stroke_join($shape, match ($stroke->join()) {
            StrokeJoin::MITER => TVG_STROKE_JOIN_MITER,
            StrokeJoin::ROUND => TVG_STROKE_JOIN_ROUND,
            StrokeJoin::BEVEL => TVG_STROKE_JOIN_BEVEL,
        }), 'tvg_shape_set_stroke_join');
        ThorVGEngine::checked(tvg_shape_set_stroke_miterlimit($shape, $stroke->miterLimit()), 'tvg_shape_set_stroke_miterlimit');
        $dashes = $stroke->dashes();
        if($dashes !== [])
        {
            ThorVGEngine::checked(tvg_shape_set_stroke_dash($shape, $dashes, count($dashes), $stroke->dashOffset()), 'tvg_shape_set_stroke_dash');
        }
        if($paint instanceof SolidPaint)
        {
            ThorVGEngine::checked(tvg_shape_set_stroke_color($shape, ...self::color($paint->components())), 'tvg_shape_set_stroke_color');
        }
        else
        {
            ThorVGEngine::checked(tvg_shape_set_stroke_gradient($shape, self::gradient($paint)), 'tvg_shape_set_stroke_gradient');
        }
        $this->add($shape);
    }

    public function glyphs(GlyphRun $run, Paint $paint): void
    {
        if(! is_null($this->leftOutAt) || is_null($run->box()))
        {
            return;
        }
        $nonZero = $run->outline(FillRule::NON_ZERO);
        $evenOdd = $run->outline(FillRule::EVEN_ODD);
        if(! is_null($nonZero) || ! is_null($evenOdd))
        {
            $shapes = [];
            $supported = true;
            foreach([[FillRule::NON_ZERO, $nonZero], [FillRule::EVEN_ODD, $evenOdd]] as [$rule, $memory])
            {
                if(is_null($memory) || $memory->count === 0)
                {
                    continue;
                }
                $shape = self::made(tvg_shape_new(), 'tvg_shape_new');
                $result = tvg_shape_append_segments($shape, $memory->kinds, $memory->segments, $memory->numbers, $memory->count);
                if($result === TVG_RESULT_NOT_SUPPORTED)
                {
                    $supported = false;
                    break;
                }
                ThorVGEngine::checked($result, 'tvg_shape_append_segments');
                $shapes[] = [$shape, $rule];
            }
            if($supported)
            {
                foreach($shapes as [$shape, $rule])
                {
                    $this->fillShape($shape, $paint, $rule);
                    $this->add($shape);
                }

                return;
            }
        }

        $this->hasMasks = true;
        $mask = $run->mask($this->scale, MaskDepth::FOUR_BYTES);
        if(is_null($mask) || $mask->width <= 0 || $mask->height <= 0)
        {
            return;
        }
        // tvg_picture_load_raw() has no stride parameter and reads width * 4 bytes per row
        if($mask->stride !== $mask->width * 4)
        {
            $this->missed[GlyphCapability::MASKS->value] = GlyphCapability::MASKS;

            return;
        }

        $x0 = $mask->left / $this->scale;
        $y0 = $mask->top / $this->scale;
        $w = $mask->width / $this->scale;
        $h = $mask->height / $this->scale;

        $fill = self::made(tvg_shape_new(), 'tvg_shape_new');
        ThorVGEngine::checked(tvg_shape_append_rect($fill, $x0, $y0, $w, $h, 0.0, 0.0, true), 'tvg_shape_append_rect');
        $this->fillShape($fill, $paint, FillRule::NON_ZERO);

        $maskPicture = self::made(tvg_picture_new(), 'tvg_picture_new');
        ThorVGEngine::checked(
            tvg_picture_load_raw($maskPicture, $mask->address, $mask->width, $mask->height, TVG_COLORSPACE_ARGB8888, true),
            'tvg_picture_load_raw',
        );
        ThorVGEngine::checked(
            tvg_paint_set_transform($maskPicture, new Tvg_Matrix(1.0 / $this->scale, 0.0, $x0, 0.0, 1.0 / $this->scale, $y0, 0.0, 0.0, 1.0)),
            'tvg_paint_set_transform',
        );
        ThorVGEngine::checked(tvg_paint_set_mask_method($fill, $maskPicture, TVG_MASK_METHOD_ALPHA), 'tvg_paint_set_mask_method');

        foreach($this->open as [, $specId])
        {
            $this->specs[$specId]['hasMask'] = true;
        }
        $currentId = $this->open[array_key_last($this->open)][1];
        $this->specs[$currentId]['children'][] = [
            'mask',
            $fill,
            self::isPureTranslation($this->local),
            $this->local[4],
            $this->local[5],
        ];
    }

    /** ThorVG reads rows of width * 4 bytes at a 4-byte aligned address. With no sampling asked it keeps its own, bilinear. */
    public function image(Image $image, float $opacity, ?ImageSampling $sampling, ?array $part): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        $this->hasImages = true;
        $format = $this->colorspace === TVG_COLORSPACE_ABGR8888 ? FormatSpec::rgba8Premultiplied() : FormatSpec::bgra8Premultiplied();
        try
        {
            $memory = is_null($part) ? $image->pixels($format) : $image->part($part[0], $part[1], $part[2], $part[3], $format);
        }
        catch(ImageException $refused)
        {
            $this->refused[$refused->getMessage()] = $refused;

            return;
        }
        if(is_null($memory) || ! $memory->format->equals($format) || $memory->address % 4 !== 0 || $memory->stride !== $memory->width * 4)
        {
            $this->missed[ImageCapability::IMAGES->value] = ImageCapability::IMAGES;

            return;
        }
        $pixels = ThorVGPixels::borrow($memory);
        $picture = self::made(tvg_picture_new(), 'tvg_picture_new');
        ThorVGEngine::checked(
            tvg_picture_load_raw($picture, $memory->address, $memory->width, $memory->height, $this->colorspace, is_null($pixels)),
            'tvg_picture_load_raw',
        );
        if(! is_null($pixels))
        {
            $this->pixels[] = $pixels;
        }
        if(! is_null($sampling))
        {
            ThorVGEngine::checked(
                tvg_picture_set_filter($picture, $sampling === ImageSampling::NEAREST ? TVG_FILTER_METHOD_NEAREST : TVG_FILTER_METHOD_BILINEAR),
                'tvg_picture_set_filter',
            );
        }
        ThorVGEngine::checked(tvg_paint_set_opacity($picture, (int) round($opacity * 255)), 'tvg_paint_set_opacity');
        $this->add($picture);
    }

    public function save(): void
    {
        $this->saves[] = [count($this->open), $this->local];
    }

    public function restore(): void
    {
        $saved = array_pop($this->saves);
        if(! is_null($saved))
        {
            array_splice($this->open, $saved[0]);
            $this->local = $saved[1];
        }
        if(! is_null($this->leftOutAt) && count($this->saves) < $this->leftOutAt)
        {
            $this->leftOutAt = null;
        }
    }

    public function transform(Matrix $matrix): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        $this->local = self::multiply($this->local, $matrix->toArray());
        $tvgMatrix = self::matrix($matrix);
        $scene = self::made(tvg_scene_new(), 'tvg_scene_new');
        ThorVGEngine::checked(tvg_paint_set_transform($scene, $tvgMatrix), 'tvg_paint_set_transform');
        $this->openScene($scene, transform: $tvgMatrix);
    }

    public function clip(Outline $outline): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        $clipper = self::clipper($outline);
        if(is_null($clipper))
        {
            $this->missed[Capability::QUADRATIC_SEGMENTS->value] = Capability::QUADRATIC_SEGMENTS;
            $this->leftOutAt = count($this->saves);

            return;
        }
        $scene = self::made(tvg_scene_new(), 'tvg_scene_new');
        ThorVGEngine::checked(tvg_paint_set_clip($scene, $clipper), 'tvg_paint_set_clip');
        $this->openScene($scene, clip: $clipper);
    }

    /**
     * Composes two affine matrices $left * $right, each as [a, b, c, d, e, f].
     *
     * @param array{float, float, float, float, float, float} $left
     * @param array{float, float, float, float, float, float} $right
     * @return array{float, float, float, float, float, float}
     */
    public static function multiply(array $left, array $right): array
    {
        [$a1, $b1, $c1, $d1, $e1, $f1] = $left;
        [$a2, $b2, $c2, $d2, $e2, $f2] = $right;

        return [
            $a1 * $a2 + $c1 * $b2,
            $b1 * $a2 + $d1 * $b2,
            $a1 * $c2 + $c1 * $d2,
            $b1 * $c2 + $d1 * $d2,
            $a1 * $e2 + $c1 * $f2 + $e1,
            $b1 * $e2 + $d1 * $f2 + $f1,
        ];
    }

    /** @param array{float, float, float, float, float, float} $m */
    public static function isPureTranslation(array $m): bool
    {
        return $m[0] === 1.0 && $m[1] === 0.0 && $m[2] === 0.0 && $m[3] === 1.0;
    }

    /** A Matrix as ThorVG's: x′ = e11·x + e12·y + e13, y′ = e21·x + e22·y + e23. */
    public static function matrix(?Matrix $matrix): Tvg_Matrix
    {
        if(is_null($matrix))
        {
            return new Tvg_Matrix(1.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0);
        }
        [$a, $b, $c, $d, $e, $f] = $matrix->toArray();

        return new Tvg_Matrix($a, $c, $e, $b, $d, $f, 0.0, 0.0, 1.0);
    }

    /**
     * A shape whose inside by the non-zero rule is the clip, or null when the outline holds a quadratic.
     *
     * @throws EngineException When ThorVG refuses a call.
     */
    public static function clipper(Outline $outline): ?Tvg_Paint
    {
        $shape = self::path($outline);
        if(! is_null($shape))
        {
            ThorVGEngine::checked(tvg_shape_set_fill_rule($shape, TVG_FILL_RULE_NON_ZERO), 'tvg_shape_set_fill_rule');
        }

        return $shape;
    }

    /**
     * A shape whose path is the outline, in one call: ext-thorvg's helper reads the segments where the outline keeps
     * them and narrows each 64-bit number to ThorVG's float as its path calls do. It answers TVG_RESULT_NOT_SUPPORTED
     * for a quadratic and leaves the shape as it was; then there is no shape. The PathMemory is held until the call
     * returns, and its owner keeps the memory.
     *
     * @throws EngineException When ThorVG refuses a call.
     */
    public static function path(Outline $outline): ?Tvg_Paint
    {
        $shape = self::made(tvg_shape_new(), 'tvg_shape_new');
        $memory = $outline->memory();
        $result = tvg_shape_append_segments($shape, $memory->kinds, $memory->segments, $memory->numbers, $memory->count);
        if($result === TVG_RESULT_NOT_SUPPORTED)
        {
            return null;
        }
        ThorVGEngine::checked($result, 'tvg_shape_append_segments');

        return $shape;
    }

    /** @throws EngineException When ThorVG made nothing. */
    public static function made(?Tvg_Paint $paint, string $call): Tvg_Paint
    {
        return $paint ?? throw new EngineException("ThorVG made nothing in {$call}().");
    }

    /** A shape for a fill or stroke, missed when its outline holds a quadratic. */
    protected function shape(Outline $outline): ?Tvg_Paint
    {
        $shape = self::path($outline);
        if(is_null($shape))
        {
            $this->missed[Capability::QUADRATIC_SEGMENTS->value] = Capability::QUADRATIC_SEGMENTS;
        }

        return $shape;
    }

    protected function fillShape(Tvg_Paint $shape, Paint $paint, FillRule $rule): void
    {
        ThorVGEngine::checked(tvg_shape_set_fill_rule($shape, $rule === FillRule::EVEN_ODD ? TVG_FILL_RULE_EVEN_ODD : TVG_FILL_RULE_NON_ZERO), 'tvg_shape_set_fill_rule');
        if($paint instanceof SolidPaint)
        {
            ThorVGEngine::checked(tvg_shape_set_fill_color($shape, ...self::color($paint->components())), 'tvg_shape_set_fill_color');
        }
        else
        {
            ThorVGEngine::checked(tvg_shape_set_gradient($shape, self::gradient($paint)), 'tvg_shape_set_gradient');
        }
    }

    protected function add(Tvg_Paint $paint): void
    {
        [$scene, $specId] = $this->open[array_key_last($this->open)];
        ThorVGEngine::checked(tvg_scene_add($scene, $paint), 'tvg_scene_add');
        $this->specs[$specId]['children'][] = $paint;
    }

    protected function openScene(Tvg_Paint $scene, ?Tvg_Matrix $transform = null, ?Tvg_Paint $clip = null): void
    {
        [$parentScene, $parentId] = $this->open[array_key_last($this->open)];
        ThorVGEngine::checked(tvg_scene_add($parentScene, $scene), 'tvg_scene_add');
        $id = count($this->specs);
        $this->specs[$id] = [
            'transform' => $transform,
            'clip' => $clip,
            'paint' => $scene,
            'children' => [],
            'hasMask' => false,
        ];
        $this->specs[$parentId]['children'][] = ['scene', $id];
        $this->open[] = [$scene, $id];
    }

    /**
     * A color as ThorVG's red, green, blue and alpha bytes, not multiplied by its alpha.
     *
     * @param array{float, float, float, float} $components
     * @return array{int, int, int, int}
     */
    protected static function color(array $components): array
    {
        return array_map(fn (float $c) => (int) round($c * 255), $components);
    }

    /**
     * A gradient of the paint's geometry, stops and spread. A radial gradient's two circles share the center: the outer
     * one has the paint's radius, the focal one none.
     */
    protected static function gradient(GradientPaint $paint): Tvg_Gradient
    {
        $g = $paint->geometry();
        if($paint->kind() === 'linear')
        {
            $gradient = tvg_linear_gradient_new() ?? throw new EngineException('ThorVG made nothing in tvg_linear_gradient_new().');
            ThorVGEngine::checked(tvg_linear_gradient_set($gradient, $g[0], $g[1], $g[2], $g[3]), 'tvg_linear_gradient_set');
        }
        else
        {
            $gradient = tvg_radial_gradient_new() ?? throw new EngineException('ThorVG made nothing in tvg_radial_gradient_new().');
            ThorVGEngine::checked(tvg_radial_gradient_set($gradient, $g[0], $g[1], $g[2], $g[0], $g[1], 0.0), 'tvg_radial_gradient_set');
        }
        $stops = array_map(
            fn (array $stop) => new Tvg_Color_Stop($stop[0], ...self::color([$stop[1], $stop[2], $stop[3], $stop[4]])),
            $paint->stops(),
        );
        ThorVGEngine::checked(tvg_gradient_set_color_stops($gradient, $stops, count($stops)), 'tvg_gradient_set_color_stops');
        ThorVGEngine::checked(tvg_gradient_set_spread($gradient, match ($paint->spread()) {
            GradientSpread::PAD => TVG_STROKE_FILL_PAD,
            GradientSpread::REPEAT => TVG_STROKE_FILL_REPEAT,
            GradientSpread::REFLECT => TVG_STROKE_FILL_REFLECT,
        }), 'tvg_gradient_set_spread');

        return $gradient;
    }
}
