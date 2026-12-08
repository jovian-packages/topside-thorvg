---
type: Module
title: Engine
description: The thorvg engine - what it makes of a request, the scene a frame keeps and what a request changes in it, the two canvases on a frame's memory, the frames it makes on a surface, what ThorVG lacks and where its partial redraw falls short, with the evidence, and what drawing measured.
resource: src/Engine/
tags: [thorvg, engines]
status: draft
generated: { by: claude-opus/5.5, at: 2026-12-08T04:27:26Z }
sources:
  - id: engine
    resource: src/Engine/
    title: ThorVGEngine, ThorVGFrame, ThorVGWalker, ThorVGNode, ThorVGCompiler, ThorVGPicture
  - id: header
    resource: ../../../php-io-extensions/thorvg/lib/thorvg/inc/thorvg.h
    title: thorvg.h, ThorVG 1.1.3's API and its documentation
  - id: source
    resource: ../../../php-io-extensions/thorvg/lib/thorvg/src/
    title: The ThorVG 1.1.3 that ext-thorvg builds
  - id: pr4830
    resource: https://github.com/thorvg/thorvg/pull/4830
    title: thorvg/thorvg#4830, "cpu_engine: fix the ALPHA_BLEND inconsistency between scalar and NEON"
  - id: issue4751
    resource: https://github.com/thorvg/thorvg/issues/4751
    title: thorvg/thorvg#4751, "cpu: partial rendering bug"
---

# Pieces

| Class | What it is |
|---|---|
| `ThorVGEngine` | extends topside's `RenderingEngineAdapter` and implements `GlyphEngine` and `ImageEngine`; registered as `thorvg` on topside's `EngineManager`, and `name()` answers that; checks for `tvg_shape_append_segments()` and `tvg_swcanvas_alloc_target()` when it is made, then calls `tvg_engine_init()` with the configured threads; gives and takes `PixelMemory`; makes frames on a surface and keeps none of them, so a frame lives as long as whoever holds it; executes requests, keeps each compiled picture; a missed capability goes to the adapter's `missed()`, which sends `CapabilityMissing` once for each[^engine] |
| `ThorVGFrame` | one frame's memory and two ThorVG canvases on it, each with the scene it keeps; gives `PixelMemory` at one address for its life |
| `ThorVGWalker` | topside's `SceneReader`: one request's walk, bringing a kept scene up to date with the lists |
| `ThorVGNode` | one place in a kept scene: a group or a picture; its ThorVG scene, its children by key, the transform, opacity and clip it was last drawn with, and shiftable slot scenes for any glyph masks it holds |
| `ThorVGCompiler` | topside's `PictureReader`, `GlyphReader` and `ImageReader`: one picture into a ThorVG scene and, when it carries glyph masks or images, a scene blueprint |
| `ThorVGPicture` | the compiled scene (never added to a canvas), a blueprint for each frame scale when the picture carries glyph masks and for each colorspace when it carries images, and the capabilities the picture missed |
| `ThorVGPixels` | an image's pixels that ThorVG borrows, one for an address while any lives |

`config/thorvg.php` has one key, `threads`, which the engine passes to `tvg_engine_init()`. ThorVG counts its inits, and only the first in the process sets the threads (`tvgInitializer.cpp` 84-96).[^source] Neither of ThorVG's other engine options is a key: the software renderer turns dirty regions on for `Default` as well as for `SmartRender` (`tvgSwRenderer.cpp` 947-948), and `Aliased` is marked "Experimental API" (`thorvg.h` 147) and changes what is drawn, which a draw list does not ask for.[^header]

# What a frame keeps

A frame keeps a ThorVG scene for as long as it lives. Its root carries the frame's scale; under it is one node for each list's root group, and under each group a node for each group and each picture it holds, in paint order. A picture is compiled once for as long as it lives (the engine's `WeakMap`), into a ThorVG scene that is never drawn: each place it is drawn holds `tvg_paint_duplicate()` of it, made the first time that place appears. A paint has one parent: ThorVG refuses a second (`tvgScene.h` 336-345, `InsufficientCondition`).[^source] A node holds its group or picture by a `WeakReference`, so the application's tree alone keeps them.

Each request, the walker compares the lists with the kept scene and changes in ThorVG only what differs:

* the nodes a scene holds and their order, by the object and its occurrence among its siblings: a new one is made, a gone one removed (`tvg_scene_remove`), a moved one moved (`tvg_scene_remove`, then `tvg_scene_insert` before its next sibling, or `tvg_scene_add` at the end: `tvg_scene_insert` with no `at` is refused, `tvgCapi.cpp` 898-902);
* a group's transform, by its six numbers (`tvg_paint_set_transform`), and its opacity (`tvg_paint_set_opacity`, the opacity times 255, rounded);
* a group's clip, by the `Outline` object: a group whose clip changed is made again, with all it holds;
* a picture, by its object: a recorded picture never changes.

Every ThorVG result is checked, and a refusal throws. A request that throws drops the scene of the canvas that drew it (`tvg_canvas_remove` of its root), so the next request builds it again, and the canvas is synced whatever happens: a canvas left drawing refuses the next update (`tvgCanvas.h` 79-85).[^source]

# Requests and the two canvases

ThorVG fixes how a canvas draws when the canvas is made (`SwRenderer::init`, `tvgSwRenderer.cpp` 947-948), and a paint belongs to the first canvas that draws it (`tvgPaint.cpp` 209; `tvgCanvas.h` 53-55 refuses it elsewhere). So a frame has two canvases on one memory, each with a scene of its own built from the same compiled pictures:

| `$holds` | Canvas | ThorVG call | `changed` |
|---|---|---|---|
| `NOTHING` | made with `TVG_ENGINE_OPTION_DEFAULT` | `tvg_canvas_draw($c, true)`: cleared, whole | the whole frame |
| `LAST_DRAW`, the frame's record set | the same | `tvg_canvas_draw($c, false)`: ThorVG clears and redraws only the regions that changed | ThorVG's dirty regions (`tvg_canvas_get_dirty_regions`, read before the sync), each as x, y, width, height; none when nothing changed |
| `LAST_DRAW`, the record not set, or a clip on a kept node added, changed or removed | the same | `tvg_canvas_draw($c, true)` | the whole frame |
| `BACKDROP` | made with `TVG_ENGINE_OPTION_NONE`, the first time it is needed | `tvg_canvas_draw($c, false)`: every paint drawn over what the memory holds, nothing cleared | the whole frame |

The frame's record says the last request drawn into this memory was a finished draw of the first canvas. It is cleared at the start of every request and set only when that canvas's draw and sync finish; a backdrop drawn by the second canvas, or a throw, leaves it unset. The first canvas keeps its own idea of what the memory holds and never reads the memory (`tvgSwRenderer.cpp` 61, 171, 324-339), so a partial redraw after the second canvas drew would be false; the record does not lean on the kernel's own mark.

With no options, ThorVG's dirty regions are off: `preRender` returns at once (`tvgSwRenderer.cpp` 327), each paint is drawn whole (437, 487), and a draw that does not clear clears nothing (`tvgCanvas.h` 112). Anti-aliasing stays on (`tvgSwRenderer.cpp` 949).[^source]

# Frames

`frame(DrawingSurface)` takes the surface's size and scale. A surface that lends no `PixelMemory`, whether it lends nothing or only other forms, gets memory of its own: a target ext-thorvg allocates for the first canvas (`tvg_swcanvas_alloc_target`), zeroed, outside PHP's `memory_limit`, in one of the two formats `makes()` answers, `FormatSpec::bgra8Premultiplied()` (`TVG_COLORSPACE_ARGB8888`) then `FormatSpec::rgba8Premultiplied()` (`TVG_COLORSPACE_ABGR8888`), its address read by `tvg_swcanvas_get_target_address`. The `PixelMemory` it gives holds that canvas as its owner; the address is valid until the canvas is freed or its target replaced, and the memory is freed with the canvas. No pixel memory is a PHP string. A frame of its own is in the first of the surface's `formats()` that `makes()` names, else in the first of `makes()`, so no surface is refused for a format; on lent `PixelMemory` `formats()` is not read. A surface that lends `PixelMemory` gets both canvases over that memory at its address, and the frame gives that same `PixelMemory`. Lent memory is refused in `frame()`, before ThorVG is handed it, when it is of another size than the surface (both sizes named), in rows ThorVG cannot address (a stride shorter than the width, not whole pixels, or an address that is 0 or not 4-byte aligned, the stride named; ThorVG takes the stride in pixels), or in a format `draws()` does not name, compared with `equals()`, naming the formats with `describe()`. `execute()` first refuses a frame that is not a `ThorVGFrame`, naming its class. A released frame refuses; `release()` lets the canvases go, and a `PixelMemory` already given, or the lender, still holds the memory.

| Format | ThorVG colorspace | Taken |
|---|---|---|
| `FormatSpec::bgra8Premultiplied()` | `TVG_COLORSPACE_ARGB8888` | made and drawn into (`makes()`, `draws()`) |
| `FormatSpec::rgba8Premultiplied()` | `TVG_COLORSPACE_ABGR8888` | made and drawn into (`makes()`, `draws()`) |
| `FormatSpec::bgra8Straight()`, `FormatSpec::rgba8Straight()` | `ARGB8888S`, `ABGR8888S` | refused. ThorVG draws premultiplied and then makes the whole memory straight after every draw (`postRender`, `tvgSwRenderer.cpp` 356-362), while a partial draw clears and redraws only its regions (324-339), so content it did not redraw is divided by its alpha again each draw. Probed: a pixel outside the changed region went 3163c780, 61c5ff80, c1ffff80 over three draws in `ARGB8888S` and stayed 19326480 in `ARGB8888`. thorvg#4751, open, is this: its scene, a half-opaque group beside a recolored square on `ARGB8888S`, differs from a new full draw by 84000 bytes (the group's color bytes) at each of its four frames, and by none on `ARGB8888`.[^issue4751] |

# What ThorVG lacks

| Capability | ThorVG | Evidence |
|---|---|---|
| `QUADRATIC_SEGMENTS` | lacks it | ThorVG's path commands are close, move, line and cubic (`thorvg.h` 154-160). ext-thorvg's `tvg_shape_append_segments()` answers `TVG_RESULT_NOT_SUPPORTED` for a quadratic and leaves the shape as it was; the fill, stroke or clip whose path holds one is left out, a clip with everything under it until its restore, and the group whose clip holds one with all it holds. The SVG loader's raising of a quadratic is not a call given to a caller. |
| `CLIP_TO_PATH` | has it | `tvg_paint_set_clip`; the clipper is a shape with `TVG_FILL_RULE_NON_ZERO` set by the driver each time one is made. A group's clip is a scene inside the group's scene, so it is cut under the group's transform. |
| `GROUP_OPACITY` | has it | `tvg_paint_set_opacity` on the group's scene, which ThorVG composites once (`tvgScene.h` 58-94, 143). |
| `GRADIENT_SPREAD` | has it | `tvg_gradient_set_spread`: pad, reflect, repeat. |
| `STROKE_DASHES` | has it | `tvg_shape_set_stroke_dash`, the pattern and its offset. |
| `STROKE_MITER_LIMIT` | has it | `tvg_shape_set_stroke_miterlimit`; past the limit a miter is cut to a bevel, topside's `MITER`. |
| `GRADIENT_HARD_STOPS` | has it | its color table takes the later color at two stops at one offset (`tvgSwFill.cpp` 88-141). Found as it is: two stops at offset 0 leave table entry 0 the first color, and a hard stop at 0 or 1 under repeat is softened by the wrap blend; nothing is built around either. |
| `GRADIENT_UNLIMITED_STOPS` | has it | `Fill::update` reallocates the stops by the count it is given (`tvgFill.h` 59-76), and the software renderer walks every one into its color table (`_genColorTable`, `tvgSwFill.cpp` 89-141). The table holds 1024 colors (`SW_COLOR_TABLE`, `tvgSwCommon.h` 36): a table of colors, not a limit on stops. |

# Glyphs

`ThorVGEngine` implements `GlyphEngine` (`RUNS` and `MASKS` true) and `ThorVGCompiler` implements `GlyphReader`. A glyph run whose outline holds no quadratic segments (CFF cubics or straight-line polygons) compiles directly to a `Tvg_Shape` via `tvg_shape_append_segments()`. A run whose outline holds quadratic segments (`TVG_RESULT_NOT_SUPPORTED`) or whose face carries no outlines draws through `MaskDepth::FOUR_BYTES` loaded with `tvg_picture_load_raw(..., TVG_COLORSPACE_ARGB8888, true)` and attached via `tvg_paint_set_mask_method(..., TVG_MASK_METHOD_ALPHA)` to a filled rectangle carrying the solid or gradient paint, without reporting `QUADRATIC_SEGMENTS`. Because `tvg_picture_load_raw()` takes no stride parameter and reads `width * 4` bytes per row, a mask whose `stride !== width * 4` is left out and reported as `GlyphCapability::MASKS` instead of throwing. Each mask-bearing picture is compiled once per frame scale into a `ThorVGPicture` blueprint; when instantiated into a `ThorVGNode`, each mask leaf sits inside a shiftable slot scene (`tvg_scene_new()`) whose translation is updated in place via `ThorVGNode::snapMasks()` whenever an enclosing group moves by fractions of a pixel, snapping upright translations to whole device pixels without recompiling or re-duplicating the picture.

# Images

The compiler asks an image for `FormatSpec::bgra8Premultiplied()` on an `ARGB8888` frame and `FormatSpec::rgba8Premultiplied()` on an `ABGR8888` one, and loads them with `tvg_picture_load_raw()`, `copy` false. ThorVG turns a picture's own memory to its canvas's byte order, and premultiplies it, before it draws (`tvgSwRenderer.cpp` 198-202); pixels already so are not written.[^source] A picture that holds images is compiled once for each colorspace.

ThorVG keeps a borrowed picture by its address alone, and hands a second load there the first's, whatever its size, until the last paint made from it is freed (`tvgLoaderMgr.cpp` 174-190, 318-338).[^source] Three things follow:

* A `ThorVGPixels` holds the `PixelMemory` of each address borrowed, and there is one for an address while any lives. The compiled picture keeps it, and so does a frame for each canvas whose scene draws it, until after the walk that took its paints out of the scene.
* An image at an address that is borrowed for pixels of another size or format is loaded with `copy` true.
* A released or dropped frame takes each scene off its canvas first. The canvas of a frame's own memory lives as long as a `PixelMemory` the frame gave, and its scene would keep the address borrowed after the image's memory was freed.

An image that only moves is drawn pixel for pixel from a whole device pixel by ThorVG (`tvgSwImage.cpp`, `imagePrepare()`).[^source] An image whose pixels come back null, in another format, in rows that are not packed, or at an address that is not 4-byte aligned is left out and named by `ImageCapability::IMAGES`; one whose pixels are refused with an `ImageException` is left out and reported through the adapter's `report()`, once each time its picture is compiled, and nothing is missed.

# Where the partial redraw falls short

Found by probe in stage 2, each comparing a partial draw on a canvas that drew the scene before with a new canvas drawing the same scene whole, every byte of the two buffers, at threads 0 and 4.

* **A clip change on a kept paint.** Removing a clip marks nothing and damages nothing (`Paint::Impl::clip`, `tvgPaint.h` 190-199), so the paints under it are not prepared again and keep their clipped spans: 0 regions, 7317 bytes off for a group's circle clip removed. An axis-aligned rectangle clip with no stroke is applied as a viewport (`tvgPaint.cpp` 248-250, `_compFastTrack`) without marking the paints under it, so adding one, changing to one or removing one redraws nothing: 8078 bytes off for an integer rectangle added to a group. A bare shape's own update is skipped before its clip is looked at (`tvgPaint.cpp` 200-203): 693 bytes off for any clip added or removed on it. A clip changed on a group to another path that is not fast-tracked worked in every case, because a group's scene is updated every draw (`tvgScene.h` 81-84) and marks `Clip`, so its children are prepared again and add their old boxes to the dirty regions (`tvgSwRenderer.cpp` 171). The rule that covers every case: a request that adds, changes or removes a clip on a kept node is drawn whole, and the node is made again.
* **Blending at a region's edge, on NEON.** This Mac's build has `THORVG_NEON_SUPPORT` (ext-thorvg's `config.m4` 101). The NEON translucent span (`tvgSwRasterSimd.cpp` 511-549) blends a span's first pixel at an address not 8-aligned and its odd last pixel with the scalar `ALPHA_BLEND`, `c × (a + 1) >> 8` (`tvgSwCommon.h` 413-417), and the pairs between with NEON's, `c × a >> 8` (`tvgSwRasterSimd.cpp` 366-369). A partial draw cuts spans at its regions' edges (`tvgSwRenderer.cpp` 437-446), so a pixel blended in a pair by a whole draw can be blended alone by a partial one. Every pixel that differed lay on a region's left edge at an odd x or its right edge at an even x, one level up. Each translucent paint over the pixel adds at most one level: six stacked translucent curves moved through 40 partial draws with no whole draw between differed by at most 2 levels, in at most 100 bytes after a draw, none off a column that was a region's edge. It does not grow: a pixel in a later region is cleared and blended again from nothing. Opaque fills are blended by the scalar path alone and matched. The AVX path rounds by `a + 1` (`tvgSwRasterSimd.cpp` 188). Upstream, thorvg#4830 changed NEON to `a + 1` and was closed unmerged on 2026-09-23 by the maintainer: "This is not worth introducing a performance regression just to align with behavior that is arguably less desirable. We'll revisit this if users report real-world issues."[^pr4830] Topside's design takes "the same picture" under `LAST_DRAW` as what the library draws for the lists, not byte equality with its own whole draw.
* **Everything else matched byte for byte**: a paint removed; overlapping paints reordered; a list added, removed or swapped; a duplicate removed or replaced in its place; a group's transform and opacity, with and without a clip on it or above it; the root's scale; several changes at once; eleven partial draws in a row, each compared.

# Measured

Measured on commit 1d41f17, with topside 24ef52b. PHP 8.4.27 ZTS with `pcov.enabled=0`, macOS arm64, threads 0. A 1024 × 768 frame of the engine's own memory; N fills, one picture each, an 8 × 6 rectangle of five segments, the last inside a group of its own; one list from the recorder the application gives. Each row is the best of seven runs, a new frame each run, `execute()` called directly.

| Request | 500 fills | 10,000 fills |
|---|---|---|
| `NOTHING`, first draw (every picture compiled, the scene built) | 2.30 ms | 55.67 ms |
| `NOTHING`, one picture removed and a new one added | 0.57 ms | 12.25 ms |
| `LAST_DRAW`, nothing changed (no region) | 0.51 ms | 10.85 ms |
| `LAST_DRAW`, the last picture's group moved by (3, 2) (three regions, 8 × 6 and smaller) | 0.51 ms | 10.86 ms |

At 10,000 fills, `LAST_DRAW` with nothing changed, which clears and fills nothing, takes 1.40 ms less than the `NOTHING` redraw; the rest of either is the request's walk over every group and picture and ThorVG's update.

[^engine]: src/Engine/
[^header]: thorvg.h
[^source]: The ThorVG 1.1.3 that ext-thorvg builds
[^pr4830]: thorvg/thorvg#4830
[^issue4751]: thorvg/thorvg#4751
