<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Rendering\Hud;
use GameEngine\Scene\Camera;
use GameEngine\Scene\Entity;
use GL\VectorGraphics\VGContext;

/** @internal Scene switching and the active scene's object tree. */
final class SceneSidebar
{
    private const WIDTH = 192;
    private const MIN_WIDTH = 156;
    private const RESIZE_HANDLE = 7;
    private const DOCK_MIN_WIDTH = 700;
    private const HEADER = 40;
    private const ROW_HEIGHT = 26;
    private const DRAG_THRESHOLD = 5.0;
    private const DROP_EDGE = 7;

    private ?bool $visibility = null;
    private bool $open = false;
    private int $windowWidth = 0;
    private int $preferredWidth = self::WIDTH;
    private int $maximumWidth = self::WIDTH;
    private ?float $resizeOffset = null;
    private int $width = 0;
    private int $height = 0;
    private int $top = 0;
    private int $sceneBottom = 0;
    private int $sceneScroll = 0;
    private int $objectScroll = 0;
    /** @var array{Entity, float, float}|null */
    private ?array $nodePress = null;
    private bool $draggingNode = false;
    private readonly FileSystemPanel $fileSystem;

    /**
     * @param Closure(): void $createScene Opens a new scene.
     * @param Closure(int): void $switchScene Activates the scene at this index.
     * @param Closure(?Entity): void $selectObject Updates selection in the viewport.
     * @param Closure(Entity, ?Entity, TreeDropPosition): ?string $dropError Checks a potential drop.
     * @param Closure(Entity, ?Entity, TreeDropPosition): void $moveNode Applies the drop.
     */
    public function __construct(
        private readonly Closure $createScene,
        private readonly Closure $switchScene,
        private readonly Closure $selectObject,
        private readonly Closure $dropError,
        private readonly Closure $moveNode,
    ) {
        $this->fileSystem = new FileSystemPanel();
    }

    public function fileSystem(): FileSystemPanel
    {
        return $this->fileSystem;
    }

    public function layout(int $width, int $height, int $toolbarHeight, int $inspectorWidth = 0): void
    {
        $this->windowWidth = $width;
        $viewportWidth = $width >= self::DOCK_MIN_WIDTH ? 224 : 96;
        $this->maximumWidth = max(1, $width - $inspectorWidth - $viewportWidth);
        $this->width = min($this->preferredWidth, $this->maximumWidth);
        $this->height = $height;
        $this->top = $toolbarHeight;
        $this->open = $this->visibility ?? ($width >= self::DOCK_MIN_WIDTH);
        $fileHeight = $this->open ? min(276, max(0, (int) round(($height - $toolbarHeight) * 0.37))) : 0;
        $this->sceneBottom = $height - $fileHeight;
        $this->fileSystem->layout($this->width, $this->sceneBottom, $fileHeight);
    }

    public function viewportInset(): int
    {
        return $this->open && $this->windowWidth >= self::DOCK_MIN_WIDTH ? $this->width : 0;
    }

    public function capturesPointer(float $x, float $y): bool
    {
        return $this->open
            ? self::contains([0, $this->top, $this->width, $this->height - $this->top], $x, $y)
            : self::contains($this->openButton(), $x, $y);
    }

    public function capturesTree(float $x, float $y): bool
    {
        return $this->open && self::contains([0, $this->top, $this->width, $this->sceneBottom - $this->top], $x, $y);
    }

    public function sceneAt(float $x, float $y, int $count): ?int
    {
        $top = $this->sceneListTop();
        $height = $this->sceneListHeight($count);
        if (!$this->capturesTree($x, $y) || !self::contains([0, $top, $this->width, $height], $x, $y)) {
            return null;
        }
        $this->sceneScroll = self::clampScroll($this->sceneScroll, $count, $height);
        return (int) floor(($y - $top + $this->sceneScroll) / self::ROW_HEIGHT);
    }

    public function isResizing(): bool
    {
        return $this->resizeOffset !== null;
    }

    public function resizeTo(float $x): void
    {
        if ($this->resizeOffset !== null) {
            $this->preferredWidth = max(self::MIN_WIDTH, min($this->maximumWidth, (int) round($x + $this->resizeOffset)));
        }
    }

    public function finishResize(): void
    {
        $this->resizeOffset = null;
    }

    public function handlePress(float $x, float $y, int $sceneCount, EditorScene $active, bool $allowDrag = true): bool
    {
        if (!$this->capturesPointer($x, $y)) {
            return false;
        }
        if (!$this->open || self::contains($this->closeButton(), $x, $y)) {
            $this->visibility = $this->open = !$this->open;
            return true;
        }
        if (self::contains($this->resizeHandle(), $x, $y)) {
            $this->resizeOffset = $this->width - $x;
            return true;
        }
        if ($this->fileSystem->capturesPointer($x, $y)) {
            $this->fileSystem->press($x, $y);
            return true;
        }
        if (self::contains($this->newButton(), $x, $y)) {
            ($this->createScene)();
            return true;
        }

        $rootTop = $this->rootTop($sceneCount);
        if (($index = $this->sceneAt($x, $y, $sceneCount)) !== null) {
            ($this->switchScene)($index);
        } elseif ($y >= $rootTop && $y < $rootTop + self::ROW_HEIGHT) {
            ($this->selectObject)(null);
        } elseif (($row = $this->rowAt($x, $y, $sceneCount, $active)) !== null) {
            [$object, $depth, $hasChildren, $rowY] = $row;
            if ($hasChildren && self::contains(self::disclosureBounds($rowY, self::indent($depth)), $x, $y)) {
                $this->toggleBranch($active, $object, $allowDrag);
            } else {
                ($this->selectObject)($object);
                if ($allowDrag) {
                    $this->nodePress = [$object, $x, $y];
                }
            }
        }

        return true;
    }

    public function hasNodePress(): bool
    {
        return $this->nodePress !== null;
    }

    public function dragNodeTo(float $x, float $y): void
    {
        if ($this->nodePress !== null && !$this->draggingNode) {
            [, $startX, $startY] = $this->nodePress;
            $this->draggingNode = hypot($x - $startX, $y - $startY) >= self::DRAG_THRESHOLD;
        }
    }

    public function releaseNode(float $x, float $y, int $sceneCount, EditorScene $active): bool
    {
        if ($this->nodePress === null) {
            return false;
        }
        $this->dragNodeTo($x, $y);
        $node = $this->nodePress[0];
        $drop = $this->draggingNode ? $this->dropAt($x, $y, $sceneCount, $active) : null;
        $this->cancelNodeDrag();
        if ($drop !== null) {
            ($this->moveNode)($node, ...$drop);
        }
        return true;
    }

    public function cancelNodeDrag(): void
    {
        $this->nodePress = null;
        $this->draggingNode = false;
    }

    /** @param list<array{Entity, int, bool}>|null $objects @return array{?Entity, TreeDropPosition}|null */
    private function dropAt(float $x, float $y, int $sceneCount, EditorScene $active, ?array $objects = null): ?array
    {
        $rootTop = $this->rootTop($sceneCount);
        if ($this->open && $y < $this->sceneBottom && self::contains([0, $rootTop, $this->width, self::ROW_HEIGHT], $x, $y)) {
            return [null, TreeDropPosition::Child];
        }
        $row = $this->rowAt($x, $y, $sceneCount, $active, $objects);
        if ($row === null) {
            return null;
        }
        $offset = $y - $row[3];
        $position = match (true) {
            $offset < self::DROP_EDGE => TreeDropPosition::Before,
            $offset >= self::ROW_HEIGHT - self::DROP_EDGE => TreeDropPosition::After,
            default => TreeDropPosition::Child,
        };
        return [$row[0], $position];
    }

    public function objectAt(float $x, float $y, int $sceneCount, EditorScene $active): ?Entity
    {
        return $this->rowAt($x, $y, $sceneCount, $active)[0] ?? null;
    }

    /** @param list<array{Entity, int, bool}>|null $objects @return array{Entity, int, bool, int}|null */
    private function rowAt(float $x, float $y, int $sceneCount, EditorScene $active, ?array $objects = null): ?array
    {
        $top = $this->objectListTop($sceneCount);
        if (!$this->open || !self::contains([0, $top, $this->width, $this->objectListHeight($sceneCount)], $x, $y)) {
            return null;
        }
        $objects ??= $this->objects($active, $sceneCount);
        $index = (int) floor(($y - $top + $this->objectScroll) / self::ROW_HEIGHT);
        return isset($objects[$index]) ? [...$objects[$index], $top + $index * self::ROW_HEIGHT - $this->objectScroll] : null;
    }

    private function toggleBranch(EditorScene $active, Entity $node, bool $selectBranch): void
    {
        if (isset($active->collapsedBranches[$node])) {
            unset($active->collapsedBranches[$node]);
            return;
        }
        $active->collapsedBranches[$node] = true;
        if ($selectBranch) {
            for ($parent = $active->selected?->parent(); $parent !== null; $parent = $parent->parent()) {
                if ($parent === $node) {
                    ($this->selectObject)($node);
                    return;
                }
            }
        }
    }

    public function handleScroll(float $y, float $wheel, int $sceneCount, EditorScene $active): void
    {
        if (!$this->open) {
            return;
        }
        $step = (int) round($wheel * self::ROW_HEIGHT);
        if ($y >= $this->sceneBottom) {
            $this->fileSystem->scroll($wheel);
        } elseif ($y >= $this->sceneListTop() && $y < $this->rootTop($sceneCount)) {
            $this->sceneScroll = self::clampScroll($this->sceneScroll - $step, $sceneCount, $this->sceneListHeight($sceneCount));
        } elseif ($y >= $this->rootTop($sceneCount)) {
            $count = count($this->objects($active, $sceneCount));
            $this->objectScroll = self::clampScroll($this->objectScroll - $step, $count, $this->objectListHeight($sceneCount));
        }
    }

    public function revealScene(int $index, int $count): void
    {
        $this->sceneScroll = self::revealRow($this->sceneScroll, $index, $this->sceneListHeight($count));
        $this->objectScroll = 0;
    }

    public function revealObject(Entity $object, int $sceneCount, EditorScene $active): void
    {
        for ($parent = $object->parent(); $parent !== null; $parent = $parent->parent()) {
            unset($active->collapsedBranches[$parent]);
        }
        foreach ($this->objects($active, $sceneCount) as $index => [$node]) {
            if ($node === $object) {
                $this->objectScroll = self::revealRow($this->objectScroll, $index, $this->objectListHeight($sceneCount));
                break;
            }
        }
    }

    public function show(): void
    {
        $this->visibility = $this->open = true;
    }

    /** @param list<EditorScene> $scenes */
    public function draw(VGContext $context, array $scenes, EditorScene $active, float $cursorX, float $cursorY, bool $sceneFocused = false): void
    {
        $hoverColor = [49, 62, 80, 255];
        $buttonColor = [43, 52, 66, 255];
        if (!$this->open) {
            $button = $this->openButton();
            self::rect($context, $button, self::contains($button, $cursorX, $cursorY) ? $hoverColor : $buttonColor, 4);
            Hud::drawBitmapText($context, 'Scenes', $button[0] + 12, $button[1] + 9, 2);
            return;
        }
        if ($this->height <= $this->top) {
            return;
        }

        $sceneCount = count($scenes);
        $sceneHeight = $this->sceneListHeight($sceneCount);
        $sceneTop = $this->sceneListTop();
        $rootTop = $this->rootTop($sceneCount);
        $objectTop = $this->objectListTop($sceneCount);
        $objectHeight = $this->objectListHeight($sceneCount);
        $objects = $this->objects($active, $sceneCount);
        $drop = $this->draggingNode ? $this->dropAt($cursorX, $cursorY, $sceneCount, $active, $objects) : null;
        [$target, $position] = $drop ?? [null, null];
        $dropAllowed = $drop === null || $this->nodePress === null
            ? null : ($this->dropError)($this->nodePress[0], ...$drop) === null;

        $context->save();
        $context->scissor(0, $this->top, $this->width, $this->sceneBottom - $this->top);
        self::rect($context, [0, $this->top, $this->width, $this->sceneBottom - $this->top], [26, 29, 36, 255]);
        self::rect($context, [0, $this->top, $this->width, self::HEADER], [34, 39, 49, 255]);
        self::rect($context, [$this->width - 1, $this->top, 1, $this->sceneBottom - $this->top], [59, 66, 80, 255]);
        Hud::drawBitmapText($context, 'Scenes', 12, $this->top + 15, 2);
        foreach ([['+ New', $this->newButton()], ['X', $this->closeButton()]] as [$label, $button]) {
            self::rect($context, $button, self::contains($button, $cursorX, $cursorY) ? $hoverColor : $buttonColor, 4);
            Hud::drawBitmapText($context, $label, $button[0] + intdiv($button[2] - strlen($label) * 8 + 2, 2), $button[1] + 8, 2);
        }

        $this->sceneScroll = self::clampScroll($this->sceneScroll, $sceneCount, $sceneHeight);
        if ($sceneHeight > 0) {
            $context->save();
            $context->intersectScissor(0, $sceneTop, $this->width - 1, $sceneHeight);
            foreach ($scenes as $index => $scene) {
                $y = $sceneTop + $index * self::ROW_HEIGHT - $this->sceneScroll;
                if ($y + self::ROW_HEIGHT > $sceneTop && $y < $sceneTop + $sceneHeight) {
                    $this->drawRow($context, $scene->name, $y, 0, $scene === $active, $cursorX, $cursorY);
                    if ($sceneFocused && $scene === $active) {
                        self::rect($context, [4, $y + 4, 2, self::ROW_HEIGHT - 8], AnimationUi::ACCENT, 1);
                    }
                }
            }
            $context->restore();
            $this->drawScrollbar($context, $sceneTop, $sceneHeight, $sceneCount, $this->sceneScroll);
        }

        self::rect($context, [0, $rootTop - 26, $this->width - 1, 1], [59, 66, 80, 255]);
        Hud::drawBitmapText($context, 'Scene Tree', 12, $rootTop - 16, 2, [145, 191, 255, 255]);
        $this->drawRow($context, $active->name, $rootTop, 0, false, $cursorX, $cursorY, dropAllowed: $target === null ? $dropAllowed : null);
        if ($objectHeight > 0) {
            $context->save();
            $context->intersectScissor(0, $objectTop, $this->width - 1, $objectHeight);
            foreach ($objects as $index => [$object, $depth, $hasChildren]) {
                $y = $objectTop + $index * self::ROW_HEIGHT - $this->objectScroll;
                if ($y + self::ROW_HEIGHT > $objectTop && $y < $this->sceneBottom) {
                    $indent = self::indent($depth);
                    $this->drawRow($context, $object->name, $y, $indent, $object === $active->selected, $cursorX, $cursorY,
                        camera: $object instanceof Camera,
                        dropAllowed: $target === $object && $position === TreeDropPosition::Child ? $dropAllowed : null,
                        collapsed: $hasChildren ? isset($active->collapsedBranches[$object]) : null);
                }
            }
            if ($target !== null && $position !== TreeDropPosition::Child && $dropAllowed !== null) {
                $this->drawDropLine($context, $objects, $objectTop, $target, $position, $dropAllowed);
            }
            if ($objects === []) {
                Hud::drawBitmapText($context, 'No nodes', 28, $objectTop + 8, 2, [156, 171, 195, 255]);
            }
            $context->restore();
            $this->drawScrollbar($context, $objectTop, $objectHeight, count($objects), $this->objectScroll);
        }
        $context->restore();
        $this->fileSystem->draw($context, $cursorX, $cursorY);
        $handle = $this->resizeHandle();
        $highlight = $this->isResizing() || self::contains($handle, $cursorX, $cursorY);
        self::rect($context, [$this->width - ($highlight ? 3 : 1), $this->top, $highlight ? 3 : 1, $this->height - $this->top],
            $highlight ? AnimationUi::ACCENT : AnimationUi::LINE);
    }

    private function drawRow(
        VGContext $context,
        string $label,
        int $y,
        int $indent,
        bool $selected,
        float $x,
        float $cursorY,
        bool $camera = false,
        ?bool $dropAllowed = null,
        ?bool $collapsed = null,
    ): void
    {
        $bounds = [6, $y + 1, $this->width - 13, self::ROW_HEIGHT - 2];
        if ($dropAllowed !== null || $selected || self::contains($bounds, $x, $cursorY)) {
            $background = match ($dropAllowed) {
                true => [38, 91, 73, 255],
                false => [106, 52, 59, 255],
                null => $selected ? [43, 75, 116, 255] : [42, 50, 64, 255],
            };
            self::rect($context, $bounds, $background, 4);
        }
        $iconX = 20 + $indent;
        $iconY = $y + intdiv(self::ROW_HEIGHT, 2);
        if ($collapsed !== null) {
            $arrowX = $indent + 10;
            $context->beginPath();
            if ($collapsed) {
                $context->moveTo($arrowX - 2, $iconY - 4);
                $context->lineTo($arrowX + 3, $iconY);
                $context->lineTo($arrowX - 2, $iconY + 4);
            } else {
                $context->moveTo($arrowX - 4, $iconY - 2);
                $context->lineTo($arrowX + 4, $iconY - 2);
                $context->lineTo($arrowX, $iconY + 3);
            }
            $context->closePath();
            $context->fillColori(174, 198, 227, 255);
            $context->fill();
        }
        if ($camera) {
            Hud::drawCameraIcon($context, $iconX, $iconY, 7, [128, 186, 237, 255]);
        } else {
            $context->beginPath();
            $context->moveTo($iconX - 5, $iconY);
            $context->lineTo($iconX, $iconY - 5);
            $context->lineTo($iconX + 5, $iconY);
            $context->lineTo($iconX, $iconY + 5);
            $context->closePath();
            $context->strokeWidth(1.5);
            $context->strokeColori(128, 186, 237, 255);
            $context->stroke();
        }

        $left = $iconX + 14;
        $characters = max(1, intdiv($this->width - $left - 9, 8));
        if (strlen($label) > $characters) {
            if ($characters >= 7) {
                $tail = intdiv($characters - 3, 2);
                $label = substr($label, 0, $characters - 3 - $tail) . '...' . substr($label, -$tail);
            } else {
                $label = substr($label, 0, $characters);
            }
        }
        Hud::drawBitmapText($context, $label, $left, $y + 8, 2);
    }

    /** @param list<array{Entity, int, bool}> $objects */
    private function drawDropLine(
        VGContext $context,
        array $objects,
        int $top,
        Entity $target,
        TreeDropPosition $position,
        bool $allowed,
    ): void {
        foreach ($objects as $index => [$node, $depth]) {
            if ($node !== $target) {
                continue;
            }
            if ($position === TreeDropPosition::After) {
                ++$index;
                while (isset($objects[$index]) && $objects[$index][1] > $depth) {
                    ++$index;
                }
            }
            $x = self::indent($depth) + 5;
            $y = max($top, min($this->sceneBottom - 2, $top + $index * self::ROW_HEIGHT - $this->objectScroll - 1));
            self::rect($context, [$x, $y, max(1, $this->width - $x - 7), 2], $allowed ? [95, 211, 155, 255] : [244, 111, 122, 255]);
            return;
        }
    }

    private function drawScrollbar(VGContext $context, int $top, int $height, int $rows, int $scroll): void
    {
        $content = $rows * self::ROW_HEIGHT;
        if ($content > $height) {
            $thumb = min($height, max(14, (int) ($height * $height / $content)));
            $offset = (int) round(($height - $thumb) * $scroll / ($content - $height));
            self::rect($context, [$this->width - 4, $top + $offset, 3, $thumb], [82, 94, 114, 255], 1);
        }
    }

    /** @return list<array{Entity, int, bool}> */
    private function objects(EditorScene $active, int $sceneCount): array
    {
        $tree = iterator_to_array($active->scene->tree(), false);
        $objects = [];
        $collapsedDepth = null;
        foreach ($tree as $index => [$node, $depth]) {
            if ($collapsedDepth !== null && $depth > $collapsedDepth) {
                continue;
            }
            $hasChildren = ($tree[$index + 1][1] ?? -1) > $depth;
            $objects[] = [$node, $depth, $hasChildren];
            $collapsedDepth = $hasChildren && isset($active->collapsedBranches[$node]) ? $depth : null;
        }
        $this->objectScroll = self::clampScroll($this->objectScroll, count($objects), $this->objectListHeight($sceneCount));
        return $objects;
    }

    private static function indent(int $depth): int
    {
        return min(7, $depth + 1) * 14;
    }

    /** @return array{int, int, int, int} */
    private static function disclosureBounds(int $y, int $indent): array
    {
        return [$indent + 3, $y, 14, self::ROW_HEIGHT];
    }

    private function sceneListTop(): int
    {
        return $this->top + self::HEADER + 4;
    }

    private function sceneListHeight(int $count): int
    {
        return min($count * self::ROW_HEIGHT, 4 * self::ROW_HEIGHT, max(0, intdiv($this->sceneBottom - $this->sceneListTop(), 3)));
    }

    private function rootTop(int $sceneCount): int
    {
        return $this->sceneListTop() + $this->sceneListHeight($sceneCount) + 34;
    }

    private function objectListTop(int $sceneCount): int
    {
        return $this->rootTop($sceneCount) + self::ROW_HEIGHT;
    }

    private function objectListHeight(int $sceneCount): int
    {
        return max(0, $this->sceneBottom - $this->objectListTop($sceneCount));
    }

    private static function clampScroll(int $scroll, int $rows, int $height): int
    {
        return max(0, min($scroll, $rows * self::ROW_HEIGHT - $height));
    }

    private static function revealRow(int $scroll, int $index, int $height): int
    {
        $top = $index * self::ROW_HEIGHT;
        return min($top, max($scroll, $top + self::ROW_HEIGHT - $height));
    }

    /** @return array{int, int, int, int} */
    private function openButton(): array
    {
        return [12, $this->top + 8, 72, 28];
    }

    /** @return array{int, int, int, int} */
    private function newButton(): array
    {
        return [$this->width - 103, $this->top + 7, 58, 26];
    }

    /** @return array{int, int, int, int} */
    private function closeButton(): array
    {
        return [$this->width - 38, $this->top + 7, 26, 26];
    }

    /** @return array{int, int, int, int} */
    private function resizeHandle(): array
    {
        return [max(0, $this->width - self::RESIZE_HANDLE), $this->top, min(self::RESIZE_HANDLE, $this->width), $this->height - $this->top];
    }

    /** @param array{int, int, int, int} $bounds */
    private static function contains(array $bounds, float $x, float $y): bool
    {
        [$left, $top, $width, $height] = $bounds;
        return $x >= $left && $x < $left + $width && $y >= $top && $y < $top + $height;
    }

    /** @param array{int, int, int, int} $bounds @param array{int, int, int, int} $color */
    private static function rect(VGContext $context, array $bounds, array $color, int $radius = 0): void
    {
        [$left, $top, $width, $height] = $bounds;
        $context->beginPath();
        $context->roundedRect($left, $top, $width, $height, $radius);
        $context->fillColori(...$color);
        $context->fill();
    }
}
