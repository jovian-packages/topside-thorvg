<?php

declare(strict_types=1);

use Surface\Images\Images;
use Surface\NutsAndBolts\Affine;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\NutsAndBolts\Image;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\ImageEngine;
use Surface\Contracts\Engines\ImageCapability;
use Surface\Contracts\NutsAndBolts\ImageSampling;
use Surface\Engines\Gfx;
use Surface\Engines\FrameRequest;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Contracts\Images\ImageException;
use Symfony\Component\Console\Output\OutputInterface;
use Voyager\Contracts\Debug\ExceptionHandler;

const RED = [255, 0, 0, 255];
const GREEN = [0, 255, 0, 255];
const BLUE = [0, 0, 255, 255];
const WHITE = [255, 255, 255, 255];
const CLEAR = [0, 0, 0, 0];

/** Rectangles painted into $memory by ThorVG: each x, y, width, height and its color. */
function paintInto(PixelMemory $memory, array ...$cells): void
{
    $canvas = tvg_swcanvas_create(TVG_ENGINE_OPTION_NONE);
    $cs = $memory->format->equals(FormatSpec::rgba8Premultiplied()) ? TVG_COLORSPACE_ABGR8888 : TVG_COLORSPACE_ARGB8888;
    tvg_swcanvas_set_target($canvas, $memory->address, intdiv($memory->stride, 4), $memory->width, $memory->height, $cs);
    foreach ($cells as [$x, $y, $width, $height, $rgba]) {
        $shape = tvg_shape_new();
        tvg_shape_append_rect($shape, $x, $y, $width, $height, 0.0, 0.0, true);
        tvg_shape_set_fill_color($shape, ...$rgba);
        tvg_canvas_add($canvas, $shape);
    }
    tvg_canvas_update($canvas);
    tvg_canvas_draw($canvas, true);
    tvg_canvas_sync($canvas);
}

/** Premultiplied memory ext-thorvg allocates, all $rgba, in blue first unless $format says. */
function pixels(int $width, int $height, array $rgba, ?FormatSpec $format = null): PixelMemory
{
    $memory = lentMemory($width, $height, $format);
    paintInto($memory, [0, 0, $width, $height, $rgba]);

    return $memory;
}

/** Red and green over blue and white, each $side pixels square. */
function quadrants(int $side = 1, ?FormatSpec $format = null): PixelMemory
{
    $memory = lentMemory(2 * $side, 2 * $side, $format);
    paintInto($memory, [0, 0, $side, $side, RED], [$side, 0, $side, $side, GREEN], [0, $side, $side, $side, BLUE], [$side, $side, $side, $side, WHITE]);

    return $memory;
}

/** $memory described again as $width x $height, with an owner of its own that says when it is let go. */
function described(PixelMemory $memory, int $width, int $height): PixelMemory
{
    return new PixelMemory($memory->address, $width, $height, $width * 4, $memory->format, new stdClass());
}

/** An image that answers the one of $memories in the first format asked for, and keeps what it was asked. */
function answering(int $width, int $height, PixelMemory ...$memories): Image
{
    return new class($width, $height, $memories) implements Image
    {
        /** @var list<list<FormatSpec>> */
        public array $asked = [];

        public function __construct(private readonly int $width, private readonly int $height, private readonly array $memories) {}

        public function size(): array
        {
            return [$this->width, $this->height];
        }

        public function pixels(FormatSpec ...$formats): ?PixelMemory
        {
            $this->asked[] = $formats;
            foreach ($this->memories as $memory) {
                if ($memory->format->equals($formats[0])) {
                    return $memory;
                }
            }

            return null;
        }

        public function part(int $x, int $y, int $width, int $height, FormatSpec ...$formats): ?PixelMemory
        {
            return $this->pixels(...$formats);
        }
    };
}

/** The application's exception handler, which keeps the message of what is reported. */
function handler(): ExceptionHandler
{
    $handler = new class implements ExceptionHandler
    {
        /** @var list<string> */
        public array $reported = [];

        public function report(Throwable $e): void
        {
            $this->reported[] = $e->getMessage();
        }

        public function shouldReport(Throwable $e): bool
        {
            return true;
        }

        public function renderForConsole(OutputInterface $output, Throwable $e): void {}
    };
    app()->registerInstance(ExceptionHandler::class, $handler);

    return $handler;
}

/** An image whose memory cannot be had. */
function refusing(): Image
{
    return new class implements Image
    {
        public function size(): array
        {
            return [10, 10];
        }

        public function pixels(FormatSpec ...$formats): ?PixelMemory
        {
            throw ImageException::noMemory(10, 10);
        }

        public function part(int $x, int $y, int $width, int $height, FormatSpec ...$formats): ?PixelMemory
        {
            throw ImageException::noMemory(10, 10);
        }
    };
}

/** @return array{Frame, list<ImageCapability>} a 100 x 100 frame of $draw, and what it missed */
function pictured(Closure $draw, float $scale = 1.0): array
{
    $frame = frame($scale);

    return [$frame, execute($frame, scene($draw))->missed];
}

it('is an ImageEngine that lacks nothing', function (): void {
    expect(engine())->toBeInstanceOf(ImageEngine::class)
        ->and(array_values(array_filter(ImageCapability::cases(), engine()->supportsImages(...))))->toBe(ImageCapability::cases());
});

it('draws an image as its own pixels, from a whole pixel, moved between pixels or not', function (float $x, float $y, float $scale, ?ImageSampling $sampling): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->transform(Affine::translation($x / $scale, $y / $scale)->multiply(Affine::scaling(1 / $scale, 1 / $scale)))
        ->image(Images::of(quadrants()), sampling: $sampling), $scale);

    expect($missed)->toBe([])
        ->and(rgba($frame, 10, 20))->toBe(RED)
        ->and(rgba($frame, 11, 20))->toBe(GREEN)
        ->and(rgba($frame, 10, 21))->toBe(BLUE)
        ->and(rgba($frame, 11, 21))->toBe(WHITE)
        ->and(rgba($frame, 9, 20))->toBe(CLEAR)
        ->and(rgba($frame, 12, 21))->toBe(CLEAR)
        ->and(rgba($frame, 10, 19))->toBe(CLEAR)
        ->and(rgba($frame, 10, 22))->toBe(CLEAR);
})->with([
    'on a pixel' => [10.0, 20.0, 1.0, null],
    'past a pixel' => [10.4, 20.3, 1.0, null],
    'before a pixel' => [9.6, 19.7, 1.0, null],
    'on a dense frame, scaled back' => [10.4, 19.6, 2.0, null],
    'smooth' => [10.4, 20.3, 1.0, ImageSampling::SMOOTH],
    'nearest' => [10.4, 20.3, 1.0, ImageSampling::NEAREST],
]);

it('covers one drawing unit with one pixel of the image', function (int $side, float $scale): void {
    [$frame] = pictured(fn (Painter $p) => $p->image(Images::of(pixels($side, $side, RED))), $scale);
    $end = (int) ($side * $scale);

    expect(rgba($frame, 1, 1))->toBe(RED)
        ->and(rgba($frame, $end - 2, $end - 2))->toBe(RED)
        ->and(rgba($frame, $end + 1, 1))->toBe(CLEAR);
})->with([[10, 2.0], [2, 20.0], [1, 20.0]]);

it('scales, turns, mirrors and shears an image under the transform', function (Affine $transform, array $red, array $green, array $blue, array $clear): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform($transform)->image(Images::of(quadrants(10))));

    expect($missed)->toBe([])
        ->and(rgba($frame, ...$red))->toBe(RED)
        ->and(rgba($frame, ...$green))->toBe(GREEN)
        ->and(rgba($frame, ...$blue))->toBe(BLUE)
        ->and(rgba($frame, ...$clear))->toBe(CLEAR);
})->with([
    'scaled' => [new Affine(2, 0, 0, 2, 50, 50), [60, 60], [80, 60], [60, 80], [40, 60]],
    'turned a quarter' => [new Affine(0, 2, -2, 0, 50, 50), [40, 60], [40, 80], [20, 60], [60, 60]],
    'mirrored' => [new Affine(-2, 0, 0, 2, 50, 50), [40, 60], [20, 60], [40, 80], [60, 60]],
    'sheared' => [new Affine(2, 0, 1, 2, 20, 50), [35, 60], [55, 60], [45, 80], [22, 80]],
]);

it('samples an image as it is asked, and smoothly when it is not', function (?ImageSampling $sampling, bool $mixed): void {
    $memory = lentMemory(2, 1);
    paintInto($memory, [0, 0, 1, 1, RED], [1, 0, 1, 1, BLUE]);
    [$frame] = pictured(fn (Painter $p) => $p->transform(Affine::scaling(40, 40))->image(Images::of($memory), sampling: $sampling));
    [$red, , $blue] = rgba($frame, 37, 20);

    expect($red > 0 && $blue > 0)->toBe($mixed);
})->with([[null, true], [ImageSampling::SMOOTH, true], [ImageSampling::NEAREST, false]]);

it('draws an image at its opacity, and what follows at its own', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p
        ->image(Images::of(pixels(10, 10, RED)), 0.5)
        ->transform(Affine::translation(20, 0))
        ->image(Images::of(pixels(10, 10, RED)))
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect(rgba($frame, 5, 5)[3])->toBeGreaterThan(125)->toBeLessThan(130)
        ->and(rgba($frame, 25, 5))->toBe(RED)
        ->and(rgba($frame, 45, 5))->toBe(BLUE);
});

it('draws a part with its first pixel at the origin, and no color of its neighbors', function (?ImageSampling $sampling): void {
    $memory = lentMemory(3, 3);
    paintInto($memory, [0, 0, 3, 3, GREEN], [1, 1, 1, 1, RED]);
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform(new Affine(20, 0, 0, 20, 10, 10))->image(Images::of($memory), sampling: $sampling, part: [1, 1, 1, 1]));

    expect($missed)->toBe([])
        ->and(rgba($frame, 11, 11))->toBe(RED)
        ->and(rgba($frame, 28, 28))->toBe(RED)
        ->and(rgba($frame, 8, 20))->toBe(CLEAR)
        ->and(rgba($frame, 31, 20))->toBe(CLEAR);
})->with([[null], [ImageSampling::SMOOTH], [ImageSampling::NEAREST]]);

it('cuts an image by the clip', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p->clip(box($p, 0, 0, 5, 100))->image(Images::of(pixels(10, 10, RED))));

    expect(rgba($frame, 2, 5))->toBe(RED)
        ->and(rgba($frame, 7, 5))->toBe(CLEAR);
});

it('asks an image for its frame\'s byte order, draws it in each, and writes nothing into it', function (): void {
    $bgra = quadrants(1, FormatSpec::bgra8Premultiplied());
    $rgba = quadrants(1, FormatSpec::rgba8Premultiplied());
    $image = answering(2, 2, $bgra, $rgba);
    $root = scene(fn (Painter $p) => $p->image($image));
    $frames = [];
    foreach ([FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Premultiplied(), FormatSpec::bgra8Premultiplied()] as $format) {
        $frames[] = $frame = engine()->frame(lending(100, 100, 1.0, lentMemory(100, 100, $format)));
        execute($frame, $root);

        expect(rgba($frame, 0, 0))->toBe(RED)
            ->and(rgba($frame, 1, 0))->toBe(GREEN)
            ->and(rgba($frame, 0, 1))->toBe(BLUE);
    }

    expect($image->asked)->toHaveCount(2)
        ->and($image->asked[0])->toEqual([FormatSpec::bgra8Premultiplied()])
        ->and($image->asked[1])->toEqual([FormatSpec::rgba8Premultiplied()])
        ->and(bytesAt($bgra, 0, 0))->toBe([0, 0, 255, 255])
        ->and(bytesAt($rgba, 0, 0))->toBe([255, 0, 0, 255])
        ->and(bytesAt($bgra, 0, 1))->toBe([255, 0, 0, 255])
        ->and(bytesAt($rgba, 0, 1))->toBe([0, 0, 255, 255]);
});

it('draws a second image where a freed one\'s memory lay', function (bool $held): void {
    $whole = pixels(40, 10, RED);
    $first = described($whole, 10, 40);
    $owner = WeakReference::create($first->owner);
    [$frame] = pictured(fn (Painter $p) => $p->image(Images::of($first)));
    $kept = $held ? $frame->give(PixelMemory::class) : null;
    unset($first, $frame);

    expect($owner->get())->toBeNull();

    [$frame] = pictured(fn (Painter $p) => $p->image(Images::of(described($whole, 40, 10))));

    expect(rgba($frame, 35, 5))->toBe(RED)
        ->and(rgba($frame, 5, 35))->toBe(CLEAR);
})->with(['its frame gone' => [false], 'its frame\'s memory still held' => [true]]);

it('draws a second image where a freed one\'s memory lay, in the frame that drew the first', function (FrameHolds $holds): void {
    $whole = pixels(40, 10, RED);
    $frame = frame();
    $root = recorder()->group();
    $list = list_of($root);
    $picture = recorder()->record(fn (Painter $p) => $p->image(Images::of(described($whole, 10, 40))));
    $root->add($picture);
    held($frame, $holds, $list);
    $root->remove($picture);
    unset($picture);
    held($frame, FrameHolds::NOTHING, $list);
    held($frame, $holds, $list);
    $root->add(recorder()->record(fn (Painter $p) => $p->image(Images::of(described($whole, 40, 10)))));
    held($frame, $holds, $list);

    expect(rgba($frame, 35, 5))->toBe(RED)
        ->and(rgba($frame, 5, 35))->toBe(CLEAR);
})->with([[FrameHolds::NOTHING], [FrameHolds::LAST_DRAW], [FrameHolds::BACKDROP]]);

it('draws two images of two sizes over the same memory', function (): void {
    $whole = pixels(40, 10, RED);
    [$frame] = pictured(fn (Painter $p) => $p
        ->image(Images::of(described($whole, 10, 40)))
        ->transform(Affine::translation(50, 50))
        ->image(Images::of(described($whole, 40, 10))));

    expect(rgba($frame, 5, 35))->toBe(RED)
        ->and(rgba($frame, 35, 5))->toBe(CLEAR)
        ->and(rgba($frame, 85, 55))->toBe(RED)
        ->and(rgba($frame, 55, 85))->toBe(CLEAR);
});

it('keeps the pixels while a frame\'s scene draws them, and lets them go with it', function (FrameHolds $holds): void {
    $memory = described(pixels(10, 10, RED), 10, 10);
    $owner = WeakReference::create($memory->owner);
    $frame = frame();
    held($frame, $holds, list_of(scene(fn (Painter $p) => $p->image(Images::of($memory)))));
    unset($memory);

    expect($owner->get())->not->toBeNull();

    held($frame, $holds, list_of(recorder()->group()));

    expect($owner->get())->toBeNull();
})->with([[FrameHolds::NOTHING], [FrameHolds::LAST_DRAW], [FrameHolds::BACKDROP]]);

it('lets the pixels go when the frame is released', function (): void {
    $memory = described(pixels(10, 10, RED), 10, 10);
    $owner = WeakReference::create($memory->owner);
    $frame = frame();
    execute($frame, scene(fn (Painter $p) => $p->image(Images::of($memory))));
    unset($memory);
    $frame->release();

    expect($owner->get())->toBeNull();
});

it('asks an image for its pixels once, however often its picture is drawn', function (): void {
    $image = answering(10, 10, pixels(10, 10, RED));
    $root = scene(fn (Painter $p) => $p->image($image));
    drawn($root);
    $frame = drawn($root, 2.0);

    expect($image->asked)->toHaveCount(1)
        ->and(rgba($frame, 15, 15))->toBe(RED);
});

it('redraws only where an image was and is, in a frame that holds its last draw', function (): void {
    $frame = frame();
    $group = scene(fn (Painter $p) => $p->image(Images::of(quadrants(5))));
    $list = list_of(recorder()->group()->add(square(60, 60, 20, blue()))->add($group));
    held($frame, FrameHolds::NOTHING, $list);
    $group->setTransform(Affine::translation(20, 0));
    $response = held($frame, FrameHolds::LAST_DRAW, $list);

    expect($response->changed)->not->toBe([])->not->toBe([[0, 0, 100, 100]])
        ->and(rgba($frame, 2, 2))->toBe(CLEAR)
        ->and(rgba($frame, 22, 2))->toBe(RED)
        ->and(rgba($frame, 27, 7))->toBe(WHITE)
        ->and(rgba($frame, 70, 70))->toBe(BLUE);
});

it('leaves out an image it cannot be given as ThorVG takes it, and draws the rest', function (Closure $memories): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->image(answering(10, 10, ...$memories()))
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect($missed)->toBe([ImageCapability::IMAGES])
        ->and(rgba($frame, 5, 5))->toBe(CLEAR)
        ->and(rgba($frame, 25, 5))->toBe(BLUE);
})->with([
    'no pixels' => [fn () => []],
    'at an odd address' => [function () {
        $memory = pixels(11, 10, RED);

        return [new PixelMemory($memory->address + 1, 10, 10, 40, $memory->format, $memory->owner)];
    }],
    'in rows that are not packed' => [function () {
        $memory = pixels(12, 10, RED);

        return [new PixelMemory($memory->address, 10, 10, 48, $memory->format, $memory->owner)];
    }],
]);

it('leaves out an image whose pixels cannot be had, draws the rest, and reports it once', function (?array $part): void {
    $handler = handler();
    $frame = frame();
    $draw = fn (Painter $p) => $p->image(refusing(), part: $part)->image(refusing(), part: $part)->fill(box($p, 20, 0, 30, 10), blue());
    $list = list_of(scene($draw));

    foreach ([1, 2] as $_) {
        $response = Gfx::pipeline('thorvg')->draw(new FrameRequest($frame, [$list], [PixelMemory::class]));

        expect($response->outcome)->toBe(FrameOutcome::DRAWN)
            ->and($response->missed)->toBe([])
            ->and(rgba($frame, 5, 5))->toBe(CLEAR)
            ->and(rgba($frame, 25, 5))->toBe(BLUE);
    }
    expect($handler->reported)->toBe(['The thorvg engine leaves out an image: There is no memory for an image of 10 by 10 pixels.']);
})->with(['whole' => [null], 'a part' => [[1, 1, 5, 5]]]);

it('reports an image it has no pixels of again for a frame in the other byte order', function (): void {
    $handler = handler();
    $list = list_of(scene(fn (Painter $p) => $p->image(refusing())));
    foreach ([FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Premultiplied()] as $format) {
        $frame = engine()->frame(lending(100, 100, 1.0, lentMemory(100, 100, $format)));
        engine()->execute(new FrameRequest($frame, [$list]));
    }

    expect($handler->reported)->toHaveCount(2);
});
