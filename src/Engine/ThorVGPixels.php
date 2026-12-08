<?php

namespace Jovian\Rendering\ThorVG\Engine;

use WeakReference;
use Surface\Engines\PixelMemory;

/**
 * An image's pixels that ThorVG borrows. ThorVG knows borrowed pixels by their address alone, and hands a second load
 * at an address the first load's picture, whatever its size, until the last paint made from it is freed
 * (tvgLoaderMgr.cpp 174-190, 318-338). So there is one of these for an address while any lives, it holds the memory,
 * and whatever keeps a paint made from the memory keeps this until after that paint is freed.
 */
class ThorVGPixels
{
    /** @var array<int, WeakReference<ThorVGPixels>> by address, for the process, as ThorVG keeps its loaded pictures */
    private static array $borrowed = [];

    private function __construct(public readonly PixelMemory $memory) {}

    /** The pixels to borrow for $memory; null while ThorVG borrows other pixels at its address, when it has to copy. */
    public static function borrow(PixelMemory $memory): ?self
    {
        $pixels = (self::$borrowed[$memory->address] ?? null)?->get();
        if(is_null($pixels))
        {
            $pixels = new self($memory);
            self::$borrowed[$memory->address] = WeakReference::create($pixels);

            return $pixels;
        }
        $held = $pixels->memory;

        return $held->width === $memory->width && $held->height === $memory->height && $held->format->equals($memory->format) ? $pixels : null;
    }

    public function __destruct()
    {
        unset(self::$borrowed[$this->memory->address]);
    }
}
