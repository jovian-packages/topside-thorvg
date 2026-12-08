# jovian/venusian-thor

[ThorVG](https://www.thorvg.org) for Venusian Topside, through [ext-thorvg](https://github.com/php-io-extensions/thorvg): the `thorvg` drawing engine. It reads a draw list into a scene ThorVG keeps for each frame and draws it on the CPU into memory of its own or memory a surface lends it. A request whose frame holds its last draw is drawn by changing only what differs, and ThorVG answers the regions it redrew.

## Requirements

- Linux or macOS, PHP 8.4+.
- [ext-thorvg](https://github.com/php-io-extensions/thorvg) 0.11, which builds the ThorVG 1.1.3 it ships with, with its `tvg_shape_append_segments()` and `tvg_swcanvas_alloc_target()`.
- venusian/topside 0.11.

## Install

```bash
composer require jovian/venusian-thor
```

The provider registers `thorvg` on topside's engine manager. Name it in config to make it the default:

```php
// config/engines.php
return ['default' => 'thorvg'];
```

Publish `config/thorvg.php` with the `thorvg-config` tag to set ThorVG's worker threads (`threads`, 0 by default, which draws on the calling thread). ThorVG counts its inits, and only the first in the process sets the threads.

## Usage

```php
use Surface\NutsAndBolts\Color;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Engines\FrameHolds;

$recorder = app('graphics.recorders')->driver();
$root = $recorder->group()->add($recorder->record(
    fn (Painter $painter) => $painter->fill(
        $painter->path()->moveTo(10, 10)->lineTo(90, 10)->lineTo(50, 90)->close(),
        new Color(1.0, 0.0, 0.0),
    ),
));

$engine = app('engines')->driver('thorvg');
$frame = $engine->frame(new OffscreenSurface(100, 100));
$engine->execute(new FrameRequest($frame, [$recorder->list($root)]));

// later, after the tree changed and nothing else wrote into the frame
$response = $engine->execute(new FrameRequest($frame, [$recorder->list($root)], holds: FrameHolds::LAST_DRAW));
$response->changed;                              // the regions ThorVG redrew
$memory = $frame->give(PixelMemory::class);      // address, width, height, stride, FormatSpec::bgra8Premultiplied()
```

## Behavior

- **Frames.** A frame is memory at one address for its life and two ThorVG canvases on it. On a surface that lends no `PixelMemory`, whether it lends nothing or only other forms, the memory is the frame's own, in `FormatSpec::bgra8Premultiplied()` or `FormatSpec::rgba8Premultiplied()` (what `makes()` answers, in that order), at the surface's size: ext-thorvg allocates it for the frame's canvas, zeroed, outside PHP's `memory_limit`, and frees it with the canvas, which the `PixelMemory` the frame gives keeps alive. A frame of its own is in the first of the surface's `formats()` that `makes()` names, else in the first of `makes()`, so no surface is refused for a format; on lent `PixelMemory` `formats()` is not read. On one that lends `PixelMemory` in `FormatSpec::bgra8Premultiplied()` or `FormatSpec::rgba8Premultiplied()` (what `draws()` answers) at the surface's size, ThorVG draws into that memory at its stride, and the frame gives that same `PixelMemory` back. Memory of another size, with rows ThorVG cannot address (a stride shorter than a row, not whole pixels, or an address that is 0 or not 4-byte aligned), or in a straight format (the refusal names the formats with `describe()`) is refused when the frame is made: into straight memory ThorVG draws premultiplied and then makes the whole memory straight after every draw, so what it did not redraw drifts. A frame's width and height are pixels; the surface's scale is how many pixels one drawing unit covers and applies to the whole request. A frame gives `PixelMemory`; no pixel is ever a PHP value.
- **What a frame keeps.** ThorVG's scene for the lists: a node for each group and each picture, kept between requests. A request changes in ThorVG only what differs: nodes added, removed or moved, a group's transform and opacity. A group whose clip changed is made again with all it holds. A picture never changes, so it is read once into a ThorVG scene for as long as it lives, and each place it is drawn holds ThorVG's duplicate of it.
- **Requests.** `execute()` draws a request's lists in order, as `$holds` says the frame is:
  - `NOTHING`: cleared and drawn whole; the whole frame changed.
  - `LAST_DRAW`: only what changed is redrawn, and the response's `changed` is ThorVG's dirty regions, none when nothing changed. It is drawn whole, the whole frame changed, unless the frame's own record says the last request drawn into it was finished this way or as `NOTHING`, and whenever a clip on a kept node was added, changed or removed: ThorVG's partial redraw does not see every clip change.
  - `BACKDROP`: every paint drawn over what the frame holds, nothing cleared, by a second canvas ThorVG makes with no options; the whole frame changed.
  It never reads the request's `$formats`: the memory is in the format ThorVG draws, and converting it is a middleware's work. It draws only into a frame of its own class, and refuses any other before ThorVG is touched. Every ThorVG result is checked; a request that throws drops the scene that drew it, and the next one draws whole from a scene built again.
- **Drawing.** Paths, cubic segments, fill rules, solid colors, linear and radial gradients with every spread, hard stops and any number of stops, caps, joins, miter limits, dashes, clips, group opacity, save, restore and transforms are ThorVG's own. A clip, in a picture or a group's, is the inside of its path by the non-zero rule. A path goes to ThorVG from its own memory in one call, whatever its length; ThorVG keeps its numbers as 32-bit floats, narrowed as its own path calls narrow them.
- **A partial redraw on NEON.** On an arm64 build ThorVG blends a translucent span's pairs of pixels by one rounding and its odd pixels by another, so a pixel at the edge of a redrawn region can be one level off what a whole draw gives, for each translucent paint over it, until a later region covers it. Upstream, the change that would align them was declined (thorvg/thorvg#4830). The engine page has the evidence.
- **Glyph runs.** The engine is a `GlyphEngine`, and answers yes to `GlyphCapability::RUNS` and `GlyphCapability::MASKS`; its compiler is a `GlyphReader`. ThorVG's text takes a string and a font name, so no run is drawn by glyph number. A run whose outline holds no quadratic segment, as a `CFF` face's, is filled from `GlyphRun::outline()` as ThorVG shapes, one for each fill rule it answers, each in one call, as every path is. ThorVG's path has no quadratic command, so a run whose outline holds one, as a TrueType face's, and a run whose face has no outlines are drawn from `GlyphRun::mask()` at the frame's scale: four bytes a pixel, loaded with `tvg_picture_load_raw()`, which copies them, and set as the alpha mask (`TVG_MASK_METHOD_ALPHA`) of a rectangle filled with the paint. Such a run is drawn, and not reported as `QUADRATIC_SEGMENTS`. A picture that holds a mask is compiled once for each frame scale. Each mask sits in a scene of its own that is moved by itself, so when a group above it moves by part of a device pixel the mask stays on a whole one and nothing is compiled again.
- **Images.** The engine is an `ImageEngine`, and answers yes to every `ImageCapability`; its compiler is an `ImageReader`. An image is asked for premultiplied pixels in the frame's own byte order, once for each byte order its picture is drawn in, and ThorVG reads them where they lie: pixels in another form it would turn in their own memory. A part is asked for as memory of its own, since ThorVG takes no stride. An image is drawn under the picture's clip and transform, with its opacity and the sampling asked for, ThorVG's own, bilinear, when none is; at its own size it is laid from a whole device pixel. ThorVG knows pixels it borrows by their address alone, so the engine holds an image's memory until every paint made from it is freed, and has ThorVG copy an image whose address it already borrows for one of another size. An image that does not give its pixels in that form, in packed rows at a 4-byte aligned address, is left out and named as `ImageCapability::IMAGES`.
- **What ThorVG lacks** is left out with all that is inside it, and the rest is drawn:

| Capability | Left out |
|---|---|
| `QUADRATIC_SEGMENTS` | the fill or stroke whose path holds a quadratic, a clip whose path holds one with everything under it until its restore, and a group whose clip holds one with all it holds: ThorVG's path has no quadratic command |
| `GlyphCapability::MASKS` | a glyph run drawn from a mask whose rows are not exactly its width × 4 bytes: `tvg_picture_load_raw()` takes no stride |

The response's `missed` names the capabilities it missed, under `LAST_DRAW` too, whether or not that part was redrawn; `supports()` answers beforehand, and one `CapabilityMissing` mail (`engine.capability.missing.thorvg`) goes out the first time each is missed, through topside's `RenderingEngineAdapter`.

## Testing

See [.okf/runbooks/testing.md](.okf/runbooks/testing.md). The tests need ext-thorvg.

## License

MIT. See [LICENSE](LICENSE).
