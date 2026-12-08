<?php

declare(strict_types=1);

use Surface\Contracts\NutsAndBolts\FillRule;
use Surface\Contracts\NutsAndBolts\GlyphRun;
use Surface\Contracts\Typography\FontFace;
use Surface\Contracts\Typography\MaskDepth;
use Surface\Contracts\Typography\ShapedRun;
use Surface\NutsAndBolts\FaceMetrics;
use Surface\NutsAndBolts\FontRequest;
use Surface\NutsAndBolts\FontSource;
use Surface\NutsAndBolts\GlyphMask;
use Surface\NutsAndBolts\GlyphMemory;
use Surface\NutsAndBolts\OutlineMemory;
use Surface\NutsAndBolts\PathMemory;
use Surface\NutsAndBolts\ShapedMemory;
use Surface\Typography\Font;
use Surface\Typography\Typography;

/*
| Self-contained synthetic OpenType font and bitmap-face fixtures for glyph-run tests. Nothing reads a system font or
| requires any extension outside this package's own.
*/

function otU16(int $v): string
{
    return pack('n', $v & 0xFFFF);
}

function otU32(int $v): string
{
    return pack('N', $v & 0xFFFFFFFF);
}

/** @param array<string, string> $tables */
function otSfnt(array $tables, int $version = 0x00010000): string
{
    ksort($tables, SORT_STRING);
    $offset = 12 + 16 * count($tables);
    $dir = otU32($version).otU16(count($tables)).otU16(0).otU16(0).otU16(0);
    $body = '';
    foreach ($tables as $tag => $bytes) {
        $dir .= str_pad($tag, 4).otU32(0).otU32($offset + strlen($body)).otU32(strlen($bytes));
        $body .= $bytes.str_repeat("\0", (4 - strlen($bytes) % 4) % 4);
    }

    return $dir.$body;
}

function otHead(int $upem = 1000): string
{
    return str_repeat("\0", 18).otU16($upem).str_repeat("\0", 24).otU16(0).str_repeat("\0", 4).otU16(0).otU16(0);
}

function otMaxp(int $glyphs, bool $cff = false): string
{
    return ($cff ? otU32(0x00005000) : otU32(0x00010000)).otU16($glyphs).($cff ? '' : str_repeat("\0", 26));
}

function otHhea(int $asc = 800, int $desc = -200, int $gap = 100, int $hMetrics = 1): string
{
    return otU32(0x00010000).otU16($asc).otU16($desc).otU16($gap).str_repeat("\0", 24).otU16($hMetrics);
}

function otOs2(int $asc = 800, int $desc = -200, int $gap = 100): string
{
    return otU16(0).otU16(0).otU16(400).str_repeat("\0", 56)
        .otU16(0x0080).str_repeat("\0", 4)
        .otU16($asc).otU16($desc).otU16($gap).otU16($asc).otU16(-$desc);
}

/** @param array<int, string> $records */
function otName(array $records): string
{
    $headerSize = 6 + count($records) * 12;
    $recs = '';
    $strings = '';
    foreach ($records as $id => $text) {
        $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        $recs .= otU16(3).otU16(1).otU16(0x0409).otU16($id).otU16(strlen($utf16)).otU16(strlen($strings));
        $strings .= $utf16;
    }

    return otU16(0).otU16(count($records)).otU16($headerSize).$recs.$strings;
}

/** @param list<array{int, int, int}> $segments */
function otCmap4(array $segments): string
{
    $segments[] = [0xFFFF, 0xFFFF, 0];
    $count = count($segments);
    $endCodes = '';
    $startCodes = '';
    $deltas = '';
    $ranges = '';
    foreach ($segments as [$start, $end, $gid]) {
        $endCodes .= otU16($end);
        $startCodes .= otU16($start);
        $delta = ($start === 0xFFFF && $end === 0xFFFF) ? 1 : (($gid - $start) & 0xFFFF);
        $deltas .= otU16($delta);
        $ranges .= otU16(0);
    }
    $sub = otU16(4).otU16(16 + $count * 8).otU16(0).otU16($count * 2).otU16(2).otU16(0).otU16(0)
        .$endCodes.otU16(0).$startCodes.$deltas.$ranges;

    return otU16(0).otU16(1).otU16(3).otU16(1).otU32(12).$sub;
}

/**
 * @param list<string> $glyphs
 * @return array{glyf: string, loca: string}
 */
function otGlyfLoca(array $glyphs): array
{
    $glyf = '';
    $loca = otU16(0);
    foreach ($glyphs as $g) {
        $glyf .= $g.(strlen($g) % 2 ? "\0" : '');
        $loca .= otU16(intdiv(strlen($glyf), 2));
    }

    return ['glyf' => $glyf, 'loca' => $loca];
}

function otBoxGlyph(int $x0, int $y0, int $x1, int $y1): string
{
    $w = $x1 - $x0;
    $h = $y1 - $y0;

    return otU16(1).otU16($x0).otU16($y0).otU16($x1).otU16($y1).otU16(3).otU16(0)
        ."\x01\x01\x01\x01"
        .otU16($x0).otU16($w).otU16(0).otU16(-$w)
        .otU16($y0).otU16(0).otU16($h).otU16(0);
}

function otArchGlyph(int $cx, int $cy, int $ex): string
{
    return otU16(1).otU16(0).otU16(0).otU16($ex).otU16($cy).otU16(2).otU16(0)
        ."\x01\x00\x01"
        .otU16(0).otU16($cx).otU16($ex - $cx)
        .otU16(0).otU16($cy).otU16(-$cy);
}

function testTrueTypeFont(string $family = 'TestTTF'): string
{
    $gl = otGlyfLoca([
        '',
        otBoxGlyph(0, 0, 400, 600),
        otArchGlyph(300, 800, 600),
        '',
    ]);
    $hmtx = otU16(500).otU16(0)
        .otU16(500).otU16(0)
        .otU16(700).otU16(0)
        .otU16(300).otU16(0);

    return otSfnt([
        'head' => otHead(1000),
        'maxp' => otMaxp(4, false),
        'hhea' => otHhea(800, -200, 0, 4),
        'OS/2' => otOs2(800, -200, 0),
        'hmtx' => $hmtx,
        'name' => otName([1 => $family, 2 => 'Regular', 4 => $family, 6 => $family]),
        'cmap' => otCmap4([
            [ord(' '), ord(' '), 3],
            [ord('A'), ord('A'), 1],
            [ord('O'), ord('O'), 2],
        ]),
        'glyf' => $gl['glyf'],
        'loca' => $gl['loca'],
    ]);
}

/** @param list<string> $items */
function otCffIndex(array $items): string
{
    if ($items === []) {
        return otU16(0);
    }
    $offset = 1;
    $offsets = otU32(1);
    $data = '';
    foreach ($items as $item) {
        $offset += strlen($item);
        $offsets .= otU32($offset);
        $data .= $item;
    }

    return otU16(count($items))."\x04".$offsets.$data;
}

function otCffInt(int $v): string
{
    return "\x1D".otU32($v);
}

function otCsInt(int $v): string
{
    return "\x1C".otU16($v);
}

function testCffFont(string $family = 'TestCFF'): string
{
    $cubic = otCsInt(0).otCsInt(0)."\x15"
        .otCsInt(0).otCsInt(800).otCsInt(600).otCsInt(0).otCsInt(0).otCsInt(-800)."\x08"
        ."\x0e";
    $charstrings = otCffIndex(["\x0e", $cubic]);
    $head = "\x01\x00\x04\x04".otCffIndex(['F']);
    $tail = otCffIndex([]).otCffIndex([]);
    $dictAt = static fn (int $csOff): string => otCffInt($csOff)."\x11";
    $csOff = strlen($head) + strlen(otCffIndex([$dictAt(0)])) + strlen($tail);
    $cff = $head.otCffIndex([$dictAt($csOff)]).$tail.$charstrings;

    return otSfnt([
        'head' => otHead(1000),
        'maxp' => otMaxp(2, true),
        'hhea' => otHhea(800, -200, 0, 2),
        'OS/2' => otOs2(800, -200, 0),
        'hmtx' => otU16(500).otU16(0).otU16(700).otU16(0),
        'name' => otName([1 => $family, 2 => 'Regular', 4 => $family, 6 => $family]),
        'cmap' => otCmap4([[ord('B'), ord('B'), 1]]),
        'CFF ' => $cff,
    ], 0x4F54544F);
}

function writeTempFont(string $bytes, string $ext): string
{
    $path = sys_get_temp_dir().'/venusian-thor-font-'.bin2hex(random_bytes(8)).'.'.$ext;
    file_put_contents($path, $bytes);

    return $path;
}

function configurePhpTypography(array $files): void
{
    app('config')->set('typography', [
        'catalog' => 'php',
        'shaper' => 'php',
        'face' => 'php',
        'typesetter' => 'php',
        'rasterizer' => 'php',
        'breaker' => 'php',
        'orderer' => 'php',
        'files' => $files,
    ]);
}

function typesetRun(string $text, string $family, float $size = 100.0): GlyphRun
{
    return Typography::set($text, new Font(new FontRequest([$family]), $size), 'en-US')->runs()[0];
}

/**
 * Bytes a ThorVG canvas holds as its target, padded to whole pixels, and their address, good for as long as it is held.
 *
 * @return array{Tvg_Canvas, int}
 */
function heldFixtureBytes(string $bytes): array
{
    $pixels = intdiv(strlen($bytes), 4) + 1; // always padded: ThorVG's binding takes no literal string
    $memory = tvg_swcanvas_create(TVG_ENGINE_OPTION_DEFAULT);
    tvg_swcanvas_set_target($memory, str_pad($bytes, $pixels * 4, "\0"), $pixels, $pixels, 1, TVG_COLORSPACE_ARGB8888) === TVG_RESULT_SUCCESS
        || throw new RuntimeException('ThorVG did not hold the bytes.');

    return [$memory, tvg_swcanvas_get_target_address($memory)];
}

function singleGlyphShapedRun(): ShapedRun
{
    return new class implements ShapedRun
    {
        private readonly ShapedMemory $memory;

        public function __construct()
        {
            // glyph, cluster, x and y advance, x and y offset
            [$record, $base] = heldFixtureBytes(pack('l6', 1, 0, 640, 0, 0, 0));
            $owner = (object) ['memory' => $record];
            $this->memory = new ShapedMemory(
                count: 1,
                glyphs: $base,
                glyphStep: 24,
                clusters: $base + 4,
                clusterStep: 24,
                xAdvances: $base + 8,
                xAdvanceStep: 24,
                yAdvances: $base + 12,
                yAdvanceStep: 24,
                xOffsets: $base + 16,
                xOffsetStep: 24,
                yOffsets: $base + 20,
                yOffsetStep: 24,
                unit: 64,
                owner: $owner,
            );
        }

        public function memory(): ShapedMemory
        {
            return $this->memory;
        }

        public function from(): int
        {
            return 0;
        }

        public function to(): int
        {
            return 1;
        }

        public function count(): int
        {
            return 1;
        }
    };
}

function bitmapRun(int $width, int $height, int $left = 0, int $top = 0, float $size = 10.0, int $coverage = 255): GlyphRun
{
    configurePhpTypography([]);
    [$bytes, $address] = heldFixtureBytes(str_repeat(chr($coverage), $width * $height));
    $owner = (object) ['memory' => $bytes];
    $lent = new GlyphMask($address, $width, $height, $width, $left, $top, MaskDepth::ONE_BYTE, 255, $owner);

    $face = new class($lent, $size) implements FontFace
    {
        private readonly FontSource $source;

        public function __construct(
            private readonly GlyphMask $mask,
            private readonly float $strike,
        ) {
            $this->source = new FontSource('/synthetic/bitmap-'.$mask->width.'x'.$mask->height.'-'.spl_object_id($this).'.otb');
        }

        public function source(): FontSource
        {
            return $this->source;
        }

        public function metrics(float $size): FaceMetrics
        {
            return new FaceMetrics($size, 0.0, 0.0);
        }

        public function outlines(): bool
        {
            return false;
        }

        public function unitsPerEm(): int
        {
            return 1000;
        }

        public function glyphCount(): int
        {
            return 2;
        }

        public function sizes(): array
        {
            return [$this->strike];
        }

        public function outline(int $glyph): ?OutlineMemory
        {
            return null;
        }

        public function mask(int $glyph, float $size): ?GlyphMask
        {
            return $glyph === 1 ? $this->mask : null;
        }
    };

    $typesetter = app('typography.typesetters')->driver('php');
    $typesetter->keepMask($face, 1, $size, $lent);

    return $typesetter->place(singleGlyphShapedRun(), 0, 1, $face, $size, 0.0, 0.0);
}

function nestedSquaresRun(FillRule $rule, float $size = 100.0): GlyphRun
{
    configurePhpTypography([]);
    [$xy, $xyAt] = heldFixtureBytes(pack('s16', 0, 0, 400, 0, 400, 400, 0, 400, 100, 100, 300, 100, 300, 300, 100, 300));
    [$tags, $tagsAt] = heldFixtureBytes("\x01\x01\x01\x01\x01\x01\x01\x01");
    [$ends, $endsAt] = heldFixtureBytes(pack('S2', 3, 7));
    $owner = (object) ['memory' => [$xy, $tags, $ends]];
    $outline = new OutlineMemory(
        points: 8,
        contours: 2,
        xy: $xyAt,
        pointStep: 4,
        coordinateBytes: 2,
        tags: $tagsAt,
        tagBits: 3,
        onCurve: 1,
        quadratic: 0,
        cubic: 2,
        ends: $endsAt,
        endBytes: 2,
        unit: 1000,
        rule: $rule,
        owner: $owner,
    );

    $face = new class($outline) implements FontFace
    {
        private readonly FontSource $source;

        public function __construct(private readonly OutlineMemory $outline)
        {
            $this->source = new FontSource('/synthetic/nested-'.$outline->rule->value.'-'.spl_object_id($this).'.otf');
        }

        public function source(): FontSource
        {
            return $this->source;
        }

        public function metrics(float $size): FaceMetrics
        {
            return new FaceMetrics($size, 0.0, 0.0);
        }

        public function outlines(): bool
        {
            return true;
        }

        public function unitsPerEm(): int
        {
            return 1000;
        }

        public function glyphCount(): int
        {
            return 2;
        }

        public function sizes(): array
        {
            return [];
        }

        public function outline(int $glyph): ?OutlineMemory
        {
            return $glyph === 1 ? $this->outline : null;
        }

        public function mask(int $glyph, float $size): ?GlyphMask
        {
            return null;
        }
    };

    $typesetter = app('typography.typesetters')->driver('php');
    $typesetter->keepOutline($face, 1, $outline);

    return $typesetter->place(singleGlyphShapedRun(), 0, 1, $face, $size, 0.0, 50.0);
}

function countingRun(GlyphRun $inner): GlyphRun
{
    return new class($inner) implements GlyphRun
    {
        public int $outlineCalls = 0;

        public int $maskCalls = 0;

        public function __construct(private readonly GlyphRun $inner) {}

        public function face(): FontFace
        {
            return $this->inner->face();
        }

        public function size(): float
        {
            return $this->inner->size();
        }

        public function memory(): GlyphMemory
        {
            return $this->inner->memory();
        }

        public function source(): FontSource
        {
            return $this->inner->source();
        }

        public function count(): int
        {
            return $this->inner->count();
        }

        public function box(): ?array
        {
            return $this->inner->box();
        }

        public function outline(FillRule $rule): ?PathMemory
        {
            $this->outlineCalls++;

            return $this->inner->outline($rule);
        }

        public function mask(float $scale, MaskDepth $depth): ?GlyphMask
        {
            $this->maskCalls++;

            return $this->inner->mask($scale, $depth);
        }
    };
}

function paddedStrideMaskRun(int $width, int $height, int $extraStride = 4): GlyphRun
{
    $inner = bitmapRun($width, $height, left: 0, top: 0);

    return new class($inner, $width, $height, $extraStride) implements GlyphRun
    {
        public function __construct(
            private readonly GlyphRun $inner,
            private readonly int $w,
            private readonly int $h,
            private readonly int $extraStride,
        ) {}

        public function face(): FontFace
        {
            return $this->inner->face();
        }

        public function size(): float
        {
            return $this->inner->size();
        }

        public function memory(): GlyphMemory
        {
            return $this->inner->memory();
        }

        public function source(): FontSource
        {
            return $this->inner->source();
        }

        public function count(): int
        {
            return $this->inner->count();
        }

        public function box(): ?array
        {
            return $this->inner->box();
        }

        public function outline(FillRule $rule): ?PathMemory
        {
            return null;
        }

        public function mask(float $scale, MaskDepth $depth): ?GlyphMask
        {
            $bpp = $depth === MaskDepth::FOUR_BYTES ? 4 : 1;
            $stride = $this->w * $bpp + $this->extraStride;
            [$buf, $at] = heldFixtureBytes(str_repeat("\xFF", $stride * $this->h));

            return new GlyphMask($at, $this->w, $this->h, $stride, 0, 0, $depth, 255, (object) ['memory' => [$buf]]);
        }
    };
}
