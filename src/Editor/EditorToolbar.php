<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Rendering\Hud;
use GL\VectorGraphics\VGContext;

/** @internal Toolbar for the scene editor. */
final class EditorToolbar
{
    private const HEIGHT = 48;
    private const COMPACT_WIDTH = 1130;
    private const SNAP_INLINE_WIDTH = 680;
    private const GRID_SIZES = [0.25, 0.5, 1.0, 2.0];
    private const GRID_SIZE_MENU_WIDTH = 104;
    private const GRID_SIZE_ROW = 28;
    private const NARROW_WIDTH = 448;
    private const STACKED_WIDTH = 328;
    private const ADD_BUTTON = [12, 8, 94, 32];
    private const MENU_WIDTH = 202;
    private const CUBE_ITEM = [16, 50, 148, 36];
    private const CAMERA_ITEM = [16, 86, 148, 36];
    private const IMPORT_ITEM = [16, 122, 148, 36];
    private const NODE_ITEM = [16, 158, 148, 36];
    private const SCENE_ITEMS = [
        'Fog', 'CanvasLayer', 'Static Floor', 'RigidBody3D', 'Area3D', 'Plane', 'Terrain', 'GPU Particles',
        'Animated Rig', 'AnimationPlayer', 'AnimationTree', 'Skeleton3D', 'Bone3D',
        'DirectionalLight3D', 'OmniLight3D', 'SpotLight3D',
        'AudioStreamPlayer', 'AudioStreamPlayer2D', 'AudioStreamPlayer3D',
    ];

    private const TOOL_BUTTONS = [
        'Move' => [0, 56],
        'Rotate' => [60, 72],
        'Scale' => [136, 64],
    ];

    private bool $menuOpen = false;
    private bool $projectMenuOpen = false;
    private bool $gridSizeMenuOpen = false;
    private TransformMode $mode = TransformMode::Move;
    private bool $compact = true;
    private int $width = 800;
    private int $windowHeight = 600;
    private int $menuScroll = 0;
    private int $projectScroll = 0;
    private bool $scaleAvailable = true;
    private bool $gridSnap = false;
    private float $gridSize = 1.0;
    private bool $objectSnap = false;
    private float $cursorX = -1.0;
    private float $cursorY = -1.0;

    /**
     * @param Closure(): void $addCube Adds a cube to the active scene.
     * @param Closure(): void $addCamera Adds a camera to the active scene.
     * @param Closure(): void $addNode Adds an empty transform node.
     * @param Closure(string): void $addSceneNode Handles the chosen scene addition.
     * @param Closure(): void $importAsset Opens asset import.
     * @param Closure(): void $toggleViews Switches between one and four views.
     * @param Closure(): void $togglePreview Toggles the scene camera preview.
     * @param Closure(ProjectAction): void $projectAction Handles a Project menu action.
     * @param Closure(): void $play Starts the game.
     * @param Closure(Input): void $exit Handles an editor exit request.
     */
    public function __construct(
        private readonly Closure $addCube,
        private readonly Closure $addCamera,
        private readonly Closure $addNode,
        private readonly Closure $addSceneNode,
        private readonly Closure $importAsset,
        private readonly Closure $toggleViews,
        private readonly Closure $togglePreview,
        private readonly Closure $projectAction,
        private readonly Closure $play,
        private readonly Closure $exit,
    ) {
    }

    /** @return array<string, string> Node names as shown in the Scene Tree picker. */
    public static function nodeChoices(): array
    {
        $choices = [
            'Cube' => 'MeshInstance3D / Cube',
            'Camera' => 'Camera',
            'Node3D' => 'Node3D',
            'StaticBody3D' => 'StaticBody3D',
            'SceneInstance3D' => 'SceneInstance3D',
            'SkinnedMesh3D' => 'SkinnedMesh3D / Import Rig',
            'Import Asset' => 'Import Asset',
        ];
        foreach (self::SCENE_ITEMS as $type) {
            if ($type !== 'Fog') {
                $choices[$type] = $type === 'GPU Particles' ? 'GPUParticles3D / GPU Particles' : $type;
            }
        }
        natcasesort($choices);
        return $choices;
    }

    public function movePointer(float $x, float $y): void
    {
        $this->cursorX = $x;
        $this->cursorY = $y;
    }

    public function layout(int $width, int $height): void
    {
        $this->width = $width;
        $this->windowHeight = $height;
        $this->compact = $width < self::COMPACT_WIDTH;
        $this->menuScroll = min($this->menuScroll, $this->menuScrollLimit());
        $this->projectScroll = min($this->projectScroll, $this->projectScrollLimit());
    }

    public function scroll(float $wheel): void
    {
        $distance = (int) round($wheel * 36);
        if ($this->menuOpen) {
            $this->menuScroll = max(0, min($this->menuScrollLimit(), $this->menuScroll - $distance));
        } elseif ($this->projectMenuOpen) {
            $this->projectScroll = max(0, min($this->projectScrollLimit(), $this->projectScroll - $distance));
        }
    }

    public function mode(): TransformMode
    {
        return $this->mode;
    }

    public function gridSnapEnabled(): bool
    {
        return $this->gridSnap;
    }

    public function gridSnapStep(): ?float
    {
        return $this->gridSnap ? $this->gridSize : null;
    }

    public function objectSnapEnabled(): bool
    {
        return $this->objectSnap;
    }

    public function setMode(TransformMode $mode): void
    {
        $this->closeMenu();
        if ($mode === TransformMode::Scale && !$this->scaleAvailable) {
            return;
        }
        $this->mode = $mode;
    }

    public function setScaleAvailable(bool $available): void
    {
        $this->scaleAvailable = $available;
        if (!$available && $this->mode === TransformMode::Scale) {
            $this->setMode(TransformMode::Move);
        }
    }

    public function closeMenu(): void
    {
        $this->menuOpen = false;
        $this->projectMenuOpen = false;
        $this->gridSizeMenuOpen = false;
        $this->menuScroll = $this->projectScroll = 0;
    }

    public function dismissGridSizeMenu(): bool
    {
        $wasOpen = $this->gridSizeMenuOpen;
        $this->gridSizeMenuOpen = false;
        return $wasOpen;
    }

    public function capturesPointer(): bool
    {
        return $this->menuOpen || $this->projectMenuOpen || $this->gridSizeMenuOpen || $this->isOverBar($this->cursorY);
    }

    public function isOverBar(float $y): bool
    {
        return $y >= 0.0 && $y < $this->height();
    }

    public function handlePress(float $x, float $y, bool $canPreview, bool $canSetGameCamera, Input $input): bool
    {
        if ($this->gridSizeMenuOpen) {
            foreach (self::GRID_SIZES as $index => $size) {
                if (self::contains($this->gridSizeItem($index), $x, $y)) {
                    $this->gridSize = $size;
                    break;
                }
            }
            $this->closeMenu();
            return true;
        }
        if (self::contains(self::ADD_BUTTON, $x, $y)) {
            $this->menuOpen = !$this->menuOpen;
            $this->projectMenuOpen = false;
            $this->menuScroll = 0;

            return true;
        }

        if (self::contains($this->projectBounds(), $x, $y)) {
            $this->projectMenuOpen = !$this->projectMenuOpen;
            $this->menuOpen = false;
            $this->projectScroll = 0;
            return true;
        }
        if (self::contains($this->playBounds(), $x, $y)) {
            $this->closeMenu();
            ($this->play)();
            return true;
        }
        if (self::contains($this->exitBounds(), $x, $y)) {
            $this->closeMenu();
            ($this->exit)($input);
            return true;
        }
        if (self::contains($this->gridSnapBounds(), $x, $y)) {
            $this->closeMenu();
            $this->gridSnap = !$this->gridSnap;
            return true;
        }
        if (self::contains($this->gridSizeBounds(), $x, $y)) {
            $this->closeMenu();
            $this->gridSizeMenuOpen = true;
            return true;
        }
        if (self::contains($this->objectSnapBounds(), $x, $y)) {
            $this->closeMenu();
            $this->objectSnap = !$this->objectSnap;
            return true;
        }

        foreach (TransformMode::cases() as $mode) {
            if (self::contains($this->toolBounds($mode), $x, $y)) {
                $this->setMode($mode);

                return true;
            }
        }

        if (self::contains($this->viewBounds(), $x, $y)) {
            $this->closeMenu();
            ($this->toggleViews)();
            return true;
        }
        if (self::contains($this->viewBounds(preview: true), $x, $y)) {
            $this->closeMenu();
            if ($canPreview) {
                ($this->togglePreview)();
            }
            return true;
        }

        if ($this->projectMenuOpen) {
            foreach (ProjectAction::available() as $index => $action) {
                if ($y >= $this->height() && self::contains($this->projectItem($index), $x, $y)
                    && ($action !== ProjectAction::SetGameCamera || $canSetGameCamera)) {
                    $this->closeMenu();
                    ($this->projectAction)($action);
                    return true;
                }
            }
            $this->closeMenu();
            return true;
        }

        if ($this->menuOpen) {
            if ($y < $this->height()) {
                return true;
            }
            $menuY = $y - ($this->height() - self::HEIGHT) + $this->menuScroll;
            if (self::contains(self::CUBE_ITEM, $x, $menuY)) {
                $this->closeMenu();
                ($this->addCube)();
            } elseif (self::contains(self::CAMERA_ITEM, $x, $menuY)) {
                $this->closeMenu();
                ($this->addCamera)();
            } elseif (self::contains(self::IMPORT_ITEM, $x, $menuY)) {
                $this->closeMenu();
                ($this->importAsset)();
            } elseif (self::contains(self::NODE_ITEM, $x, $menuY)) {
                $this->closeMenu();
                ($this->addNode)();
            } else {
                foreach (self::SCENE_ITEMS as $index => $type) {
                    if (self::contains(self::sceneItem($index), $x, $menuY)) {
                        $this->closeMenu();
                        ($this->addSceneNode)($type);
                        return true;
                    }
                }
                if (!self::contains(self::menuBounds(), $x, $menuY)) {
                    $this->closeMenu();
                }
            }

            return true;
        }

        return $this->isOverBar($y);
    }

    public function draw(
        VGContext $context,
        int $width,
        bool $fourViews,
        bool $preview,
        bool $canPreview,
        bool $canSetGameCamera,
    ): void {
        $height = $this->height();
        self::fillRect($context, [0, 0, $width, $height], [27, 28, 31, 255]);
        self::fillRect($context, [0, $height - 1, $width, 1], [57, 60, 66, 255]);

        $buttonHovered = self::contains(self::ADD_BUTTON, $this->cursorX, $this->cursorY);
        $buttonColor = match (true) {
            $this->menuOpen => [43, 63, 92, 255],
            $buttonHovered => [59, 61, 67, 255],
            default => [43, 45, 49, 255],
        };
        self::fillRect($context, self::ADD_BUTTON, $buttonColor, 4);

        $context->strokeWidth(1.6);
        $context->lineCap(VGContext::LINECAP_ROUND);

        $context->beginPath();
        $context->moveTo(24, 24);
        $context->lineTo(34, 24);
        $context->moveTo(29, 19);
        $context->lineTo(29, 29);
        $context->strokeColori(126, 221, 151, 255);
        $context->stroke();

        Hud::drawBitmapText($context, 'Add', 45, 19, 2);
        $context->beginPath();
        $context->moveTo(83, 22);
        $context->lineTo(87, 26);
        $context->lineTo(91, 22);
        $context->strokeColori(182, 189, 199, 255);
        $context->stroke();

        foreach (TransformMode::cases() as $mode) {
            $bounds = $this->toolBounds($mode);
            [$left, $top, $buttonWidth] = $bounds;
            $enabled = $mode !== TransformMode::Scale || $this->scaleAvailable;
            $color = match (true) {
                $mode === $this->mode => [39, 84, 146, 255],
                $enabled && self::contains($bounds, $this->cursorX, $this->cursorY) => [59, 61, 67, 255],
                default => [43, 45, 49, 255],
            };
            self::fillRect($context, $bounds, $color, 4);
            $labelWidth = strlen($mode->value) * 8 - 2;
            Hud::drawBitmapText($context, $mode->value, $left + intdiv($buttonWidth - $labelWidth, 2), $top + 11, 2,
                $enabled ? [235, 242, 255, 255] : [145, 153, 166, 255]);
        }

        $this->drawViewButton($context, $this->viewBounds(), '4 Views', $fourViews, true);
        $this->drawViewButton($context, $this->viewBounds(preview: true), $preview ? 'Exit View' : 'View Cam', $preview, $canPreview);
        $this->drawViewButton($context, $this->projectBounds(), 'Project', $this->projectMenuOpen, true);
        $this->drawViewButton($context, $this->playBounds(), 'Play', false, true);
        $this->drawViewButton($context, $this->exitBounds(), 'Exit', false, true);
        $this->drawViewButton($context, $this->gridSnapBounds(), 'Grid Snap', $this->gridSnap, true);
        $sizeBounds = $this->gridSizeBounds();
        $this->drawViewButton($context, $sizeBounds, (string) $this->gridSize, $this->gridSizeMenuOpen, true);
        [$sizeLeft, $sizeTop, $sizeWidth] = $sizeBounds;
        $arrow = $sizeLeft + $sizeWidth - 8;
        $context->beginPath();
        $context->moveTo($arrow - 4, $sizeTop + 14);
        $context->lineTo($arrow, $sizeTop + 18);
        $context->lineTo($arrow + 4, $sizeTop + 14);
        $context->strokeColori(182, 189, 199, 255);
        $context->stroke();
        $this->drawViewButton($context, $this->objectSnapBounds(), 'Object Snap', $this->objectSnap, true);

        if ($this->menuOpen) {
            $context->save();
            $context->scissor(0, $height, $width, max(0, $this->windowHeight - $height));
            $context->translate(0, $height - self::HEIGHT - $this->menuScroll);
            $this->drawMenu($context);
            $context->restore();
        }
        if ($this->projectMenuOpen) {
            $context->save();
            $context->scissor(0, $height, $width, max(0, $this->windowHeight - $height));
            $this->drawProjectMenu($context, $canSetGameCamera);
            $context->restore();
        }
        if ($this->gridSizeMenuOpen) {
            self::fillRect($context, $this->gridSizeMenuBounds(), [35, 40, 49, 255], 5);
            foreach (self::GRID_SIZES as $index => $size) {
                $this->drawViewButton($context, $this->gridSizeItem($index), $size . ' units', $size === $this->gridSize, true);
            }
        }
    }

    public function height(): int
    {
        $height = match (true) {
            !$this->compact => self::HEIGHT,
            $this->width < self::STACKED_WIDTH => 168,
            $this->width < self::NARROW_WIDTH => 128,
            default => 88,
        };
        return $height + ($this->width < self::SNAP_INLINE_WIDTH ? 40 : 0);
    }

    /** @return array{int, int, int, int} */
    private function toolBounds(TransformMode $mode): array
    {
        [$offset, $width] = self::TOOL_BUTTONS[$mode->value];

        return [($this->compact ? 12 : 118) + $offset, $this->compact ? 48 : 8, $width, 32];
    }

    /** @return array{int, int, int, int} */
    private function viewBounds(bool $preview = false): array
    {
        [$left, $top] = !$this->compact ? [330, 8] : ($this->width < self::NARROW_WIDTH ? [12, 88] : [224, 48]);

        return [$left + ($preview ? 88 : 0), $top, $preview ? 90 : 82, 32];
    }

    /** @return array{int, int, int, int} */
    private function projectBounds(): array
    {
        return [$this->compact ? 118 : 520, 8, 84, 32];
    }

    /** @return array{int, int, int, int} */
    private function playBounds(): array
    {
        if ($this->width < self::STACKED_WIDTH) {
            return [12, 128, 54, 32];
        }
        if ($this->width < self::NARROW_WIDTH) {
            return [198, 88, 54, 32];
        }
        return [$this->compact ? 212 : 614, 8, 54, 32];
    }

    /** @return array{int, int, int, int} */
    private function exitBounds(): array
    {
        [$left, $top, $width, $height] = $this->playBounds();

        return [$left + $width + 10, $top, $width, $height];
    }

    /** @return array{int, int, int, int} */
    private function gridSnapBounds(): array
    {
        [$left, $top] = match (true) {
            !$this->compact => [742, 8],
            $this->width >= self::SNAP_INLINE_WIDTH => [414, 48],
            default => [max(0, min(12, $this->width - 248)), $this->height() - 40],
        };
        return [$left, $top, 82, 32];
    }

    /** @return array{int, int, int, int} */
    private function gridSizeBounds(): array
    {
        [$left, $top, $width, $height] = $this->gridSnapBounds();
        return [$left + $width + 6, $top, 58, $height];
    }

    /** @return array{int, int, int, int} */
    private function objectSnapBounds(): array
    {
        [$left, $top, $width, $height] = $this->gridSizeBounds();
        return [$left + $width + 6, $top, 96, $height];
    }

    /** @return array{int, int, int, int} */
    private function gridSizeMenuBounds(): array
    {
        [$left] = $this->gridSizeBounds();
        $height = count(self::GRID_SIZES) * self::GRID_SIZE_ROW + 8;
        $top = max(0, min($this->height() + 4, $this->windowHeight - $height - 4));
        return [min($left, max(0, $this->width - self::GRID_SIZE_MENU_WIDTH - 4)), $top, self::GRID_SIZE_MENU_WIDTH, $height];
    }

    /** @return array{int, int, int, int} */
    private function gridSizeItem(int $index): array
    {
        [$left, $top, $width] = $this->gridSizeMenuBounds();
        return [$left + 4, $top + 4 + $index * self::GRID_SIZE_ROW, $width - 8, self::GRID_SIZE_ROW - 2];
    }

    /** @return array{int, int, int, int} */
    private function projectItem(int $index): array
    {
        $left = max(4, min($this->projectBounds()[0], $this->width - 174));
        return [$left + 4, $this->height() + 4 + 30 * $index - $this->projectScroll, 166, 30];
    }

    private function menuScrollLimit(): int
    {
        return max(0, $this->height() + self::menuBounds()[3] + 4 - $this->windowHeight);
    }

    private function projectScrollLimit(): int
    {
        return max(0, $this->height() + 8 + 30 * count(ProjectAction::available()) - $this->windowHeight);
    }

    private function drawProjectMenu(VGContext $context, bool $canSetGameCamera): void
    {
        [$left, $top] = $this->projectItem(0);
        $actions = ProjectAction::available();
        self::fillRect($context, [$left - 4, $top - 4, 174, 8 + count($actions) * 30], [35, 40, 49, 255], 5);
        foreach ($actions as $index => $action) {
            $bounds = $this->projectItem($index);
            $enabled = $action !== ProjectAction::SetGameCamera || $canSetGameCamera;
            if ($enabled && self::contains($bounds, $this->cursorX, $this->cursorY)) {
                self::fillRect($context, $bounds, [39, 84, 146, 255], 3);
            }
            Hud::drawBitmapText($context, $action->value, $bounds[0] + 10, $bounds[1] + 10, 2,
                $enabled ? [235, 242, 255, 255] : [145, 153, 166, 255]);
        }
    }

    /** @param array{int, int, int, int} $bounds */
    private function drawViewButton(VGContext $context, array $bounds, string $label, bool $active, bool $enabled): void
    {
        [$left, $top, $width] = $bounds;
        $color = match (true) {
            $active => [39, 84, 146, 255],
            $enabled && self::contains($bounds, $this->cursorX, $this->cursorY) => [59, 61, 67, 255],
            default => [43, 45, 49, 255],
        };
        self::fillRect($context, $bounds, $color, 4);
        $textLeft = $left + intdiv($width - strlen($label) * 8 + 2, 2);
        Hud::drawBitmapText($context, $label, $textLeft, $top + 11, 2, $enabled ? [235, 242, 255, 255] : [145, 153, 166, 255]);
    }

    private function drawMenu(VGContext $context): void
    {
        $menu = self::menuBounds();
        self::fillRect($context, [13, 49, $menu[2], $menu[3] + 1], [0, 0, 0, 130], 5);
        self::fillRect($context, $menu, [64, 67, 72, 255], 5);
        self::fillRect($context, [13, 47, $menu[2] - 2, $menu[3] - 2], [35, 37, 41, 255], 4);
        $menuY = $this->cursorY - ($this->height() - self::HEIGHT) + $this->menuScroll;
        foreach ([self::CUBE_ITEM, self::CAMERA_ITEM, self::IMPORT_ITEM, self::NODE_ITEM] as $item) {
            if (self::contains($item, $this->cursorX, $menuY)) {
                self::fillRect($context, $item, [39, 84, 146, 255], 3);
            }
        }

        $context->beginPath();
        $context->moveTo(29, 60);
        $context->lineTo(36, 64);
        $context->lineTo(36, 72);
        $context->lineTo(29, 76);
        $context->lineTo(22, 72);
        $context->lineTo(22, 64);
        $context->closePath();
        $context->moveTo(22, 64);
        $context->lineTo(29, 68);
        $context->lineTo(36, 64);
        $context->moveTo(29, 68);
        $context->lineTo(29, 76);
        $context->strokeColori(164, 192, 236, 255);
        $context->stroke();

        Hud::drawBitmapText($context, 'Cube', 45, 63, 2);

        Hud::drawCameraIcon($context, 29, 104, 8, [164, 192, 236, 255]);
        Hud::drawBitmapText($context, 'Camera', 45, 99, 2);

        $context->beginPath();
        $context->moveTo(29, 131);
        $context->lineTo(29, 141);
        $context->moveTo(25, 137);
        $context->lineTo(29, 141);
        $context->lineTo(33, 137);
        $context->moveTo(22, 141);
        $context->lineTo(22, 148);
        $context->lineTo(36, 148);
        $context->lineTo(36, 141);
        $context->strokeColori(164, 192, 236, 255);
        $context->stroke();
        Hud::drawBitmapText($context, 'Import Asset', 45, 135, 2);

        $context->beginPath();
        $context->moveTo(22, 176);
        $context->lineTo(29, 169);
        $context->lineTo(36, 176);
        $context->lineTo(29, 183);
        $context->closePath();
        $context->stroke();
        Hud::drawBitmapText($context, 'Node3D', 45, 171, 2);

        foreach (self::SCENE_ITEMS as $index => $type) {
            $item = self::sceneItem($index);
            if (self::contains($item, $this->cursorX, $menuY)) {
                self::fillRect($context, $item, [39, 84, 146, 255], 3);
            }
            $top = $item[1];
            $context->beginPath();
            if ($type === 'Fog') {
                foreach ([13, 18, 23] as $offset) {
                    $context->moveTo(22, $top + $offset);
                    $context->lineTo(36, $top + $offset);
                }
            } else {
                $canvas = $type === 'CanvasLayer';
                $context->rect(22, $top + ($canvas ? 17 : 11), 14, $canvas ? 6 : 14);
            }
            $context->strokeColori(...($type === 'RigidBody3D' ? [123, 211, 177, 255] : [164, 192, 236, 255]));
            $context->stroke();
            Hud::drawBitmapText($context, $type, 45, $top + 13, 2);
        }
    }

    /** @return array{int, int, int, int} */
    private static function sceneItem(int $index): array
    {
        return [16, 194 + 36 * $index, self::MENU_WIDTH - 8, 36];
    }

    private static function menuBounds(): array
    {
        return [12, 46, self::MENU_WIDTH, 152 + 36 * count(self::SCENE_ITEMS)];
    }

    /** @param array{int, int, int, int} $bounds Left, top, width, and height. */
    private static function contains(array $bounds, float $x, float $y): bool
    {
        [$left, $top, $width, $height] = $bounds;

        return $x >= $left && $x < $left + $width && $y >= $top && $y < $top + $height;
    }

    /**
     * @param array{int, int, int, int} $bounds Left, top, width, and height.
     * @param array{int, int, int, int} $color Red, green, blue, and alpha.
     */
    private static function fillRect(VGContext $context, array $bounds, array $color, int $radius = 0): void
    {
        [$left, $top, $width, $height] = $bounds;
        $context->beginPath();
        $context->roundedRect($left, $top, $width, $height, $radius);
        $context->fillColori(...$color);
        $context->fill();
    }
}
