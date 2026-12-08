<?php

namespace Jovian\Rendering\ThorVG\Engine;

use WeakMap;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Graphics\SceneReader;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;

/**
 * One request's walk over a frame's kept scene, bringing it up to date with the lists. A node is kept for each group
 * object and for each occurrence of a picture object among its siblings. What it compares, against what the node was
 * last drawn with, is all it changes in ThorVG:
 *
 * - which nodes a scene holds and their order, by the object and its occurrence: a new one is made, a gone one removed,
 *   a moved one moved;
 * - a group's transform, by its six numbers, and its opacity;
 * - a group's clip, by the Outline object: a group whose clip changed is made again, with all it holds;
 * - a picture, by its object: a picture never changes once recorded, so a node for it is instantiated once from its
 *   compiled scene at the frame's scale, and any glyph mask slots update only their subpixel snap transform when an
 *   enclosing group's fractional offset changes.
 *
 * A request that adds, changes or removes a clip on a kept node is drawn full: ThorVG's partial redraw does not see
 * every clip change, and which ones it misses depends on how it fast-tracks the clipper.
 *
 * A group whose clip holds a quadratic is left out with all it holds. What a picture left out is named by the picture,
 * each time it is walked.
 */
class ThorVGWalker implements SceneReader
{
    /** @var array<string, EngineCapability> */
    protected array $missed = [];

    /** @var list<ImageException> */
    protected array $refused = [];

    /** @var array<int, ThorVGPixels> the images' pixels the scene borrows once the walk is finished, by object id */
    protected array $pixels = [];

    /** Whether a clip on a kept node was added, changed or removed. */
    protected bool $clipChanged = false;

    /** How many groups deep the walk is inside a group that is left out; 0 while drawing. */
    protected int $leftOut = 0;

    /** @var list<array{ThorVGNode, array<string, ThorVGNode>, array<int, int>, array{float, float, float, float, float, float}}> each open node, children met, object occurrences and cumulative group transform */
    protected array $open;

    /** @param WeakMap<Picture, ThorVGPicture> $kept the pictures compiled by earlier walks */
    public function __construct(
        protected readonly ThorVGNode $root,
        protected readonly WeakMap $kept,
        protected readonly float $scale,
        protected readonly int $colorspace,
    ) {
        $this->open = [[$root, [], [], [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]]];
    }

    /** @return list<EngineCapability> */
    public function missed(): array
    {
        return array_values($this->missed);
    }

    /** @return list<ImageException> why each image a picture compiled in this walk left out had no pixels */
    public function refused(): array
    {
        return $this->refused;
    }

    /** @return array<int, ThorVGPixels> the images' pixels the scene borrows once the walk is finished */
    public function pixels(): array
    {
        return $this->pixels;
    }

    public function clipChanged(): bool
    {
        return $this->clipChanged;
    }

    /** Makes the root hold the lists met, once every list has been read. */
    public function finish(): void
    {
        $this->root->hold($this->open[0][1]);
    }

    public function enter(Group $group): void
    {
        if($this->leftOut > 0)
        {
            $this->leftOut++;

            return;
        }
        $key = $this->meet($group);
        $last = array_key_last($this->open);
        $kept = $this->open[$last][0]->children[$key] ?? null;
        $clip = $group->clip();
        if(! is_null($kept) && $kept->clip !== $clip)
        {
            $this->clipChanged = true;
            $kept = null;
        }
        $node = $kept ?? $this->group($group);
        if(is_null($node))
        {
            $this->missed[Capability::QUADRATIC_SEGMENTS->value] = Capability::QUADRATIC_SEGMENTS;
            $this->leftOut = 1;

            return;
        }

        $matrix = $group->transform();
        $transform = is_null($matrix) ? null : $matrix->toArray();
        if($node->transform !== $transform)
        {
            ThorVGEngine::checked(tvg_paint_set_transform($node->paint, ThorVGCompiler::matrix($matrix)), 'tvg_paint_set_transform');
            $node->transform = $transform;
        }
        $opacity = $group->opacity();
        if($node->opacity !== $opacity)
        {
            ThorVGEngine::checked(tvg_paint_set_opacity($node->paint, (int) round($opacity * 255)), 'tvg_paint_set_opacity');
            $node->opacity = $opacity;
        }

        $cumulative = is_null($transform)
            ? $this->open[$last][3]
            : ThorVGCompiler::multiply($this->open[$last][3], $transform);

        $this->open[$last][1][$key] = $node;
        $this->open[] = [$node, [], [], $cumulative];
    }

    public function leave(Group $group): void
    {
        if($this->leftOut > 0)
        {
            $this->leftOut--;

            return;
        }
        [$node, $met] = array_pop($this->open);
        $node->hold($met);
    }

    public function picture(Picture $picture): void
    {
        if($this->leftOut > 0)
        {
            return;
        }
        $last = array_key_last($this->open);
        $cumulative = $this->open[$last][3];
        if(ThorVGCompiler::isPureTranslation($cumulative))
        {
            $groupPure = true;
            $dx = $cumulative[4] * $this->scale;
            $dy = $cumulative[5] * $this->scale;
            $groupFx = $dx - floor($dx);
            $groupFy = $dy - floor($dy);
            if($groupFx === 0.0)
            {
                $groupFx = 0.0;
            }
            if($groupFy === 0.0)
            {
                $groupFy = 0.0;
            }
        }
        else
        {
            $groupPure = false;
            $groupFx = 0.0;
            $groupFy = 0.0;
        }

        $compiled = $this->kept[$picture] ??= ThorVGCompiler::compile($picture, $this->scale, $this->colorspace);
        $this->missed += $compiled->missedFor($picture, $this->scale, $this->colorspace);
        array_push($this->refused, ...$compiled->takeRefused());
        foreach($compiled->pixelsFor($picture, $this->scale, $this->colorspace) as $pixels)
        {
            $this->pixels[spl_object_id($pixels)] = $pixels;
        }

        $key = $this->meet($picture);
        $kept = $this->open[$last][0]->children[$key] ?? null;
        if(! is_null($kept))
        {
            $kept->snapMasks($this->scale, $groupPure, $groupFx, $groupFy);
            $this->open[$last][1][$key] = $kept;

            return;
        }

        [$scene, $slots] = $compiled->instantiate($picture, $this->scale, $this->colorspace);
        $node = new ThorVGNode($picture, $scene, $scene, maskSlots: $slots);
        $node->snapMasks($this->scale, $groupPure, $groupFx, $groupFy);
        $this->open[$last][1][$key] = $node;
    }

    /** The key of $of among the children of the node open now, counting each time the same object is met. */
    protected function meet(Group|Picture $of): string
    {
        $last = array_key_last($this->open);
        $id = spl_object_id($of);
        $occurrence = $this->open[$last][2][$id] = ($this->open[$last][2][$id] ?? -1) + 1;
        $key = ThorVGNode::key($of, $occurrence);
        $kept = $this->open[$last][0]->children[$key] ?? null;
        if(! is_null($kept) && ! $kept->isFor($of))
        {
            unset($this->open[$last][0]->children[$key]);
            ThorVGEngine::checked(tvg_scene_remove($this->open[$last][0]->container, $kept->paint), 'tvg_scene_remove');
        }

        return $key;
    }

    /**
     * A new node for $group: a scene that takes its transform and opacity, holding a clipped scene when it has a clip.
     * Null when its clip holds a quadratic.
     */
    protected function group(Group $group): ?ThorVGNode
    {
        $scene = ThorVGCompiler::made(tvg_scene_new(), 'tvg_scene_new');
        $clip = $group->clip();
        if(is_null($clip))
        {
            return new ThorVGNode($group, $scene, $scene);
        }
        $clipper = ThorVGCompiler::clipper($clip);
        if(is_null($clipper))
        {
            return null;
        }
        $clipped = ThorVGCompiler::made(tvg_scene_new(), 'tvg_scene_new');
        ThorVGEngine::checked(tvg_paint_set_clip($clipped, $clipper), 'tvg_paint_set_clip');
        ThorVGEngine::checked(tvg_scene_add($scene, $clipped), 'tvg_scene_add');

        return new ThorVGNode($group, $scene, $clipped, $clip);
    }
}
