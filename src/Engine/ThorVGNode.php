<?php

namespace Jovian\Rendering\ThorVG\Engine;

use Tvg_Paint;
use Tvg_Matrix;
use WeakReference;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\NutsAndBolts\Outline;

/**
 * One place in a frame's kept scene: a group, or one occurrence of a picture. Its paint is ThorVG's scene for it,
 * and a group's children are held in $container, which is its own scene or, when it has a clip, the clipped scene
 * inside it. A group keeps the transform, opacity and clip it was last drawn with, so a request changes only what
 * differs. A picture carrying glyph masks keeps its shiftable slot scenes and the enclosing group's snap state.
 */
class ThorVGNode
{
    /** @var array<string, ThorVGNode> the children as ThorVG holds them, by key, in paint order */
    public array $children = [];

    /** @var array{float, float, float, float, float, float}|null the transform last set; null for none */
    public ?array $transform = null;

    public float $opacity = 1.0;

    /** @var array{bool, float, float}|null the group snap state last applied to $maskSlots */
    public ?array $maskSnap = null;

    /** @var WeakReference<Group|Picture>|null what the node is for, held weakly so the application's tree alone keeps it; null for a frame's root */
    protected readonly ?WeakReference $of;

    /**
     * @param Outline|null $clip the group's clip, the object it was made with
     * @param list<array{Tvg_Paint, bool, float, float}> $maskSlots each mask's slot scene, whether its picture-local transform is a pure translation, and its local tx, ty
     */
    public function __construct(
        Group|Picture|null $of,
        public readonly Tvg_Paint $paint,
        public readonly Tvg_Paint $container,
        public readonly ?Outline $clip = null,
        public readonly array $maskSlots = [],
    ) {
        $this->of = is_null($of) ? null : WeakReference::create($of);
    }

    /** Whether the node is for $of. */
    public function isFor(Group|Picture $of): bool
    {
        return $this->of?->get() === $of;
    }

    /**
     * Updates each mask slot's subpixel snap translation for the enclosing group's transform without recompiling or
     * re-duplicating the picture.
     */
    public function snapMasks(float $scale, bool $groupPure, float $groupFx, float $groupFy): void
    {
        if($this->maskSlots === [])
        {
            return;
        }
        $state = [$groupPure, $groupFx, $groupFy];
        if($this->maskSnap === $state)
        {
            return;
        }
        foreach($this->maskSlots as [$slot, $pureLocal, $localTx, $localTy])
        {
            if($groupPure && $pureLocal)
            {
                $devX = $groupFx + $localTx * $scale;
                $devY = $groupFy + $localTy * $scale;
                $snapDx = (floor($devX + 0.5) - $devX) / $scale;
                $snapDy = (floor($devY + 0.5) - $devY) / $scale;
            }
            else
            {
                $snapDx = 0.0;
                $snapDy = 0.0;
            }
            ThorVGEngine::checked(
                tvg_paint_set_transform($slot, new Tvg_Matrix(1.0, 0.0, $snapDx, 0.0, 1.0, $snapDy, 0.0, 0.0, 1.0)),
                'tvg_paint_set_transform',
            );
        }
        $this->maskSnap = $state;
    }

    /** A node's key among its siblings: what it is for and which occurrence of it. */
    public static function key(Group|Picture $of, int $occurrence): string
    {
        return spl_object_id($of).':'.$occurrence;
    }

    /**
     * Makes ThorVG hold $wanted as this node's children, in that order. A child not wanted is removed. Then, in paint
     * order, a child already in its place is left there; any other, new or kept elsewhere, is put before the first kept
     * child not yet passed, or added at the end when none is left, so a scene built anew or grown at its end is only
     * added to.
     *
     * @param array<string, ThorVGNode> $wanted by key, in paint order
     */
    public function hold(array $wanted): void
    {
        $now = [];
        foreach($this->children as $key => $child)
        {
            if(($wanted[$key] ?? null) === $child)
            {
                $now[] = $key;
            }
            else
            {
                ThorVGEngine::checked(tvg_scene_remove($this->container, $child->paint), 'tvg_scene_remove');
            }
        }

        $moved = [];
        $next = 0;
        foreach($wanted as $key => $child)
        {
            while(isset($now[$next], $moved[$now[$next]]))
            {
                $next++;
            }
            if(($now[$next] ?? null) === $key)
            {
                $next++;
                continue;
            }
            if(isset($this->children[$key]) && $this->children[$key] === $child)
            {
                ThorVGEngine::checked(tvg_scene_remove($this->container, $child->paint), 'tvg_scene_remove');
                $moved[$key] = true;
            }
            if(isset($now[$next]))
            {
                ThorVGEngine::checked(tvg_scene_insert($this->container, $child->paint, $wanted[$now[$next]]->paint), 'tvg_scene_insert');
            }
            else
            {
                ThorVGEngine::checked(tvg_scene_add($this->container, $child->paint), 'tvg_scene_add');
            }
        }

        $this->children = $wanted;
    }
}
