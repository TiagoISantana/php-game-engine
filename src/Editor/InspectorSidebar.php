<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Animation\AnimationPlayer;
use GameEngine\Animation\AnimationTree;
use GameEngine\Audio\AudioBuses;
use GameEngine\Audio\AudioStreamPlayer;
use GameEngine\Audio\AudioStreamPlayer2D;
use GameEngine\Audio\AudioStreamPlayer3D;
use GameEngine\Input;
use GameEngine\Rendering\Hud;
use GameEngine\Scene\Area3D;
use GameEngine\Scene\Bone3D;
use GameEngine\Scene\Camera;
use GameEngine\Scene\CanvasLayer;
use GameEngine\Scene\CollisionObject3D;
use GameEngine\Scene\Entity;
use GameEngine\Scene\GlobalLighting;
use GameEngine\Scene\GPUParticles3D;
use GameEngine\Scene\Light3D;
use GameEngine\Scene\LightKind;
use GameEngine\Scene\MeshInstance3D;
use GameEngine\Scene\RigidBody3D;
use GameEngine\Scene\SceneInstance3D;
use GameEngine\Scene\Skeleton3D;
use GameEngine\Scene\SkinnedMesh3D;
use GameEngine\Scene\StaticBody3D;
use GL\VectorGraphics\VGContext;

/** @internal The right dock for node transforms and scene lighting. */
final class InspectorSidebar
{
    private const WIDTH = 264;
    private const HEADER = 40;
    private const CONTENT_HEIGHT = 398;
    private const RIGID_FIELDS = ['mass' => 'Mass', 'gravityScale' => 'Gravity Scale', 'bounce' => 'Bounce'];
    private const COLLISION_FIELDS = ['collisionLayer' => 'Collision Layer', 'collisionMask' => 'Collision Mask'];
    private const VISIBILITY_FIELDS = ['visibilityRangeBegin' => 'Range Start', 'visibilityRangeEnd' => 'Range End'];
    private const PARTICLE_FIELDS = ['amount' => 'Amount', 'lifetime' => 'Lifetime', 'speed' => 'Speed', 'pointSize' => 'Point Size'];
    private const GROUPS = [
        'position' => ['Local Position', 224],
        'rotation' => ['Local Rotation Deg', 272],
        'scale' => ['Local Scale', 320],
    ];
    private const AXES = ['x', 'y', 'z'];

    private ?bool $visibility = null;
    private bool $open = false;
    private bool $showLighting = false;
    private ?LightingSidebar $lighting = null;
    private ?string $collisionLabel = null;
    private bool $hasNodeTools = false;
    private ?AudioBuses $audioBuses = null;
    private int $width = 0;
    private int $height = 0;
    private int $top = 0;
    private int $contentHeight = self::CONTENT_HEIGHT;
    private float $scroll = 0.0;
    /** @var array{Entity, string, ?string}|null */
    private ?array $field = null;
    private string $text = '';
    private bool $selectAll = false;
    private bool $changed = false;
    private string $error = '';

    /**
     * @param Closure(): void $onLightingChange
     * @param Closure(Entity, string, ?string, float): void $applyProperty
     * @param Closure(): void $chooseParent
     * @param Closure(Entity): void $chooseScript
     * @param Closure(Entity): void $clearScript
     * @param Closure(Entity): void $editGroups
     * @param Closure(Entity): void $openSourceScene
     * @param Closure(Entity): void $editMaterial
     * @param Closure(Entity): void $editAnimation
     * @param Closure(bool): void $editSkyImage
     * @param Closure(AudioStreamPlayer, string): void $editAudio
     * @param (Closure(Entity): void)|null $editCollision
     * @param (Closure(Area3D): void)|null $editTriggers
     * @param (Closure(CanvasLayer): void)|null $editOverlay
     * @param (Closure(Camera): void)|null $editCameraEffect
     * @param (Closure(Entity): void)|null $editNodeTools
     */
    public function __construct(
        private readonly Closure $onLightingChange,
        private readonly Closure $applyProperty,
        private readonly Closure $chooseParent,
        private readonly Closure $chooseScript,
        private readonly Closure $clearScript,
        private readonly Closure $editGroups,
        private readonly Closure $openSourceScene,
        private readonly Closure $editMaterial,
        private readonly Closure $editAnimation,
        private readonly Closure $editSkyImage,
        private readonly ?Closure $editAudio = null,
        private readonly ?Closure $editCollision = null,
        private readonly ?Closure $editTriggers = null,
        private readonly ?Closure $editOverlay = null,
        private readonly ?Closure $editCameraEffect = null,
        private readonly ?Closure $editNodeTools = null,
    ) {
    }

    public function setAudioBuses(AudioBuses $buses): void
    {
        $this->audioBuses = $buses;
    }

    public function setLighting(?GlobalLighting $lighting): void
    {
        if ($lighting === null) {
            $this->lighting = null;
        } else {
            $this->lighting ??= new LightingSidebar($lighting, $this->editSkyImage, $this->onLightingChange);
            $this->lighting->setLighting($lighting);
        }
    }

    public function showLightingControls(): void
    {
        if (!$this->open) {
            $this->visibility = $this->open = true;
        }
        $this->showLighting = true;
        $this->lighting?->scrollToTop();
    }

    public function layout(int $width, int $height, int $top, ?Entity $selected, ?string $collisionLabel = null): void
    {
        $this->width = $width;
        $this->height = $height;
        $this->top = $top;
        $this->open = $this->visibility ?? ($width >= 600);
        $this->collisionLabel = $collisionLabel;
        $this->hasNodeTools = $selected !== null && $selected->originScene === null && $this->editNodeTools !== null;
        $fields = $selected === null ? [] : self::scalarFields($selected);
        $this->contentHeight = $fields === [] ? self::CONTENT_HEIGHT : 415 + 31 * count($fields);
        if ($selected instanceof CanvasLayer) {
            $this->contentHeight = 262;
        }
        if ($selected instanceof AudioStreamPlayer) {
            $this->contentHeight += 102;
        }
        if ($selected !== null && ($selected->mesh !== null || self::animationLabel($selected) !== null) && $selected->originScene === null) {
            $this->contentHeight += 39;
        }
        if ($this->collisionLabel !== null) {
            $this->contentHeight += 36;
        }
        if ($selected instanceof Area3D && $selected->originScene === null && $this->editTriggers !== null) {
            $this->contentHeight += 39;
        }
        $this->scroll = min($this->scroll, $this->maxScroll());
        $this->lighting?->layout($this->left(), $top + self::HEADER, $width, $height);
    }

    public function viewportInset(): int
    {
        return $this->open && $this->width >= 560 ? self::WIDTH : 0;
    }

    public function panelWidth(): int
    {
        return $this->open ? $this->width - $this->left() : 0;
    }

    public function capturesPointer(float $x, float $y): bool
    {
        return $this->open
            ? self::contains([$this->left(), $this->top, $this->width - $this->left(), $this->height - $this->top], $x, $y)
            : self::contains($this->openButton(), $x, $y);
    }

    public function acceptsAssetDrop(float $x, float $y): bool
    {
        return $this->open && !$this->showLighting && $y >= $this->top + self::HEADER && $this->capturesPointer($x, $y);
    }

    public function acceptsSkyImageDrop(float $x, float $y): bool
    {
        return $this->open && $this->showLighting && $this->capturesPointer($x, $y)
            && $this->lighting?->acceptsSkyImageDrop($y) === true;
    }

    public function handleScroll(float $x, float $y, float $wheel): void
    {
        if (!$this->open || !$this->capturesPointer($x, $y)) {
            return;
        }
        if ($this->showLighting) {
            $this->lighting?->handleScroll($wheel);
        } else {
            $this->scroll = max(0, min($this->maxScroll(), $this->scroll - $wheel * 32.0));
        }
    }

    public function handlePress(float $x, float $y, ?Entity $selected): bool
    {
        if (!$this->capturesPointer($x, $y)) {
            return false;
        }
        if (!$this->open || self::contains($this->closeButton(), $x, $y)) {
            $this->visibility = $this->open = !$this->open;
            return true;
        }
        if ($y < $this->top + self::HEADER) {
            if (self::contains($this->tab(false), $x, $y)) {
                $this->showLighting = false;
            } elseif (self::contains($this->tab(true), $x, $y)) {
                $this->showLighting = true;
            }
        } elseif ($this->showLighting) {
            $this->lighting?->handlePress($x, $y);
        } elseif ($selected !== null) {
            if ($selected->originScene !== null) {
                if (self::contains($this->parentButton(), $x, $y)) {
                    ($this->openSourceScene)($selected);
                }
            } elseif ($this->hasNodeTools && self::contains($this->nodeToolsButton(), $x, $y)) {
                ($this->editNodeTools)($selected);
            } elseif ($selected instanceof SceneInstance3D && self::contains($this->sourceButton(), $x, $y)) {
                ($this->openSourceScene)($selected);
            } elseif (self::contains($this->parentButton(), $x, $y)) {
                ($this->chooseParent)();
            } elseif (self::contains($this->scriptButton($selected), $x, $y)) {
                ($this->chooseScript)($selected);
            } elseif ($selected->hasScript() && self::contains($this->clearScriptButton(), $x, $y)) {
                ($this->clearScript)($selected);
            } elseif (self::contains($this->groupsButton(), $x, $y)) {
                ($this->editGroups)($selected);
            } elseif ($selected instanceof Camera && $this->editCameraEffect !== null && self::contains($this->cameraEffectButton(), $x, $y)) {
                ($this->editCameraEffect)($selected);
            } elseif ($selected instanceof CanvasLayer && $this->editOverlay !== null && self::contains($this->overlayButton(), $x, $y)) {
                ($this->editOverlay)($selected);
            } elseif ($selected instanceof Area3D && $this->editTriggers !== null && self::contains($this->triggerButton(), $x, $y)) {
                ($this->editTriggers)($selected);
            } elseif ($this->collisionLabel !== null && $this->editCollision !== null
                && self::contains($this->collisionButton($selected), $x, $y)) {
                ($this->editCollision)($selected);
            } elseif ($selected->mesh !== null && self::contains($this->materialButton(), $x, $y)) {
                ($this->editMaterial)($selected);
            } elseif (self::animationLabel($selected) !== null && self::contains($this->materialButton(), $x, $y)) {
                ($this->editAnimation)($selected);
            } else {
                if ($selected instanceof AudioStreamPlayer && $this->editAudio !== null) {
                    foreach ($this->audioButtons($selected) as $action => [$bounds]) {
                        if (self::contains($bounds, $x, $y)) {
                            ($this->editAudio)($selected, $action);
                            return true;
                        }
                    }
                }
                foreach ($this->fields($selected) as [$property, $axis, $bounds]) {
                    if (self::contains($bounds, $x, $y)) {
                        $this->field = [$selected, $property, $axis];
                        $this->text = self::displayValue($selected, $property, $axis);
                        $this->selectAll = true;
                        $this->changed = false;
                        $this->error = '';
                        break;
                    }
                }
            }
        }
        return true;
    }

    public function isEditing(): bool
    {
        return $this->field !== null;
    }

    public function cancelEdit(): void
    {
        $this->field = null;
        $this->error = '';
    }

    public function commitEdit(): void
    {
        if ($this->field === null) {
            return;
        }
        [$entity, $property, $axis] = $this->field;
        $this->field = null;
        if (!$this->changed) {
            return;
        }
        $value = (float) $this->text;
        if (!is_numeric($this->text) || !is_finite($value) || abs($value) > 3.4e38) {
            $this->error = 'Enter a finite number.';
            return;
        }
        if ($property === 'scale' && $value < 0.01) {
            $this->error = 'Scale must be at least 0.01.';
            return;
        }
        if ($property === 'mass' && $value < 0.001) {
            $this->error = 'Mass must be at least 0.001.';
            return;
        }
        if ($property === 'bounce' && ($value < 0.0 || $value > 1.0)) {
            $this->error = 'Bounce must be from 0 to 1.';
            return;
        }
        if (isset(self::COLLISION_FIELDS[$property]) && ($value < 0 || $value > CollisionObject3D::ALL_LAYERS || floor($value) !== $value)) {
            $this->error = 'Use a 32-bit bitmask.';
            return;
        }
        if (isset(self::VISIBILITY_FIELDS[$property]) && $value < 0.0) {
            $this->error = 'Use a nonnegative distance.';
            return;
        }
        $range = match ($property) {
            'amount' => [0.0, 32768.0],
            'lifetime' => [0.05, 30.0],
            'speed' => [$entity instanceof AnimationPlayer ? -100.0 : 0.0, 100.0],
            'loopPoseInterval' => [0.0, 60.0],
            'pointSize' => [1.0, 80.0],
            'energy' => [0.0, 1000.0],
            'red', 'green', 'blue' => [0.0, 1.0],
            'range' => [0.01, 10000.0],
            'spotAngle' => [1.0, 89.0],
            'volumeDb' => [AudioBuses::MIN_DB, AudioBuses::MAX_DB],
            'pitchScale' => [0.25, 4.0],
            'maxDistance' => [0.0, 1.0e8],
            'unitSize' => [0.01, 1.0e8],
            default => null,
        };
        if ($range !== null && ($value < $range[0] || $value > $range[1])) {
            $this->error = 'Use ' . $range[0] . ' to ' . $range[1] . '.';
            return;
        }
        $this->error = '';
        ($this->applyProperty)($entity, $property, $axis, $property === 'rotation' ? deg2rad($value) : $value);
    }

    /** @param array{key?:int, modifiers?:int, text?:string} $event */
    public function handleInput(array $event, Input $input): bool
    {
        if ($this->field === null) {
            return false;
        }
        if (isset($event['text'])) {
            $this->insert($event['text']);
            return true;
        }
        if (!isset($event['key'])) {
            return false;
        }
        $key = $event['key'];
        $command = (($event['modifiers'] ?? 0) & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0;
        if (in_array($key, [GLFW_KEY_ENTER, GLFW_KEY_KP_ENTER, GLFW_KEY_TAB], true)) {
            $this->commitEdit();
        } elseif ($command && $key === GLFW_KEY_A) {
            $this->selectAll = true;
        } elseif ($command && $key === GLFW_KEY_V) {
            $this->insert(trim($input->clipboardText()));
        } elseif ($key === GLFW_KEY_BACKSPACE || $key === GLFW_KEY_DELETE) {
            $this->text = $this->selectAll ? '' : substr($this->text, 0, -1);
            $this->selectAll = false;
            $this->changed = true;
        }
        return true;
    }

    public function dragTo(float $x): void
    {
        $this->lighting?->dragTo($x);
    }

    public function stopDrag(): void
    {
        $this->lighting?->stopDrag();
    }

    public function draw(VGContext $context, ?Entity $selected, bool $choosingParent): void
    {
        if (!$this->open) {
            $this->drawButton($context, $this->openButton(), 'Inspector');
            return;
        }
        $left = $this->left();
        $width = $this->width - $left;
        self::rect($context, [$left, $this->top, $width, max(0, $this->height - $this->top)], [26, 29, 36, 255]);
        self::rect($context, [$left, $this->top, 1, max(0, $this->height - $this->top)], [59, 66, 80, 255]);
        self::rect($context, [$left + 1, $this->top, $width - 1, self::HEADER], [34, 39, 49, 255]);
        $this->drawButton($context, $this->tab(false), 'Inspector', !$this->showLighting);
        $this->drawButton($context, $this->tab(true), 'Lighting', $this->showLighting);
        $this->drawButton($context, $this->closeButton(), 'X');

        $bodyTop = $this->top + self::HEADER;
        if ($this->height <= $bodyTop) {
            return;
        }
        if ($this->showLighting && $this->lighting !== null) {
            $this->lighting->draw($context);
            return;
        }

        $context->save();
        $context->scissor($left + 1, $bodyTop, $width - 1, $this->height - $bodyTop);
        if ($this->showLighting) {
            Hud::drawBitmapText($context, 'No scene lighting', $left + 12, $bodyTop + 16, 2);
        } elseif ($selected === null) {
            Hud::drawBitmapText($context, 'Select a node', $left + 12, $bodyTop + 16, 2);
        } else {
            $this->drawNode($context, $selected, $choosingParent);
            if ($this->hasNodeTools) {
                $this->drawButton($context, $this->nodeToolsButton(), 'Node Tools / Visual Events');
            }
        }
        $context->restore();
    }

    private function drawNode(VGContext $context, Entity $entity, bool $choosingParent): void
    {
        $left = $this->left() + 12;
        $top = $this->contentTop();
        $type = match (true) {
            $entity instanceof Camera => 'Camera3D',
            $entity instanceof CanvasLayer => 'CanvasLayer',
            $entity instanceof StaticBody3D => 'StaticBody3D',
            $entity instanceof RigidBody3D => 'RigidBody3D',
            $entity instanceof Area3D => 'Area3D',
            $entity instanceof SceneInstance3D => 'SceneInstance3D',
            $entity instanceof GPUParticles3D => 'GPUParticles3D',
            $entity instanceof AnimationPlayer => 'AnimationPlayer',
            $entity instanceof AnimationTree => 'AnimationTree',
            $entity instanceof Skeleton3D => 'Skeleton3D',
            $entity instanceof Bone3D => 'Bone3D',
            $entity instanceof SkinnedMesh3D => 'SkinnedMesh3D',
            $entity instanceof Light3D => $entity->kind->value,
            $entity instanceof AudioStreamPlayer3D => 'AudioStreamPlayer3D',
            $entity instanceof AudioStreamPlayer2D => 'AudioStreamPlayer2D',
            $entity instanceof AudioStreamPlayer => 'AudioStreamPlayer',
            default => $entity->mesh === null ? 'Node3D' : 'MeshInstance3D',
        };
        Hud::drawBitmapText($context, $entity->name, $left, $top + 14, 2);
        Hud::drawBitmapText($context, $type, $left, $top + 33, 2, [151, 179, 216, 255]);
        if ($entity->originScene !== null) {
            $source = $entity instanceof SceneInstance3D ? $entity->sourceScene : $entity->originScene;
            Hud::drawBitmapText($context, 'Edit Source Scene', $left, $top + 62, 2, [151, 179, 216, 255]);
            $this->drawButton($context, $this->parentButton(), $source);
            return;
        }
        if ($entity instanceof SceneInstance3D) {
            $this->drawButton($context, $this->sourceButton(), 'Source');
        }
        Hud::drawBitmapText($context, 'Parent', $left, $top + 62, 2, [151, 179, 216, 255]);
        $this->drawButton($context, $this->parentButton(), $choosingParent ? 'Choose in Scene Tree' : ($entity->parent()?->name ?? 'Scene Root'), $choosingParent);
        Hud::drawBitmapText($context, 'Script', $left, $top + 120, 2, [151, 179, 216, 255]);
        $this->drawButton($context, $this->scriptButton($entity), $entity->hasScript() ? 'Edit PHP Script' : 'New PHP Script');
        if ($entity->hasScript()) {
            $this->drawButton($context, $this->clearScriptButton(), 'Clear');
        }
        Hud::drawBitmapText($context, 'Groups', $left, $top + 167, 2, [151, 179, 216, 255]);
        $groupNames = $entity->groups();
        $this->drawButton($context, $this->groupsButton(), $groupNames === [] ? 'Edit Groups' : implode(', ', $groupNames));
        if ($entity instanceof CanvasLayer) {
            if ($this->editOverlay !== null) {
                $this->drawButton($context, $this->overlayButton(), 'Edit 2D Overlay');
            }
            return;
        }
        foreach (self::GROUPS as $property => [$label, $offset]) {
            if ($property !== 'scale' || !$entity instanceof Camera) {
                Hud::drawBitmapText($context, $label, $left, $top + $offset, 2, [151, 179, 216, 255]);
            }
        }
        if ($entity instanceof Camera && $this->editCameraEffect !== null) {
            Hud::drawBitmapText($context, 'View Effect', $left, $top + 320, 2, [151, 179, 216, 255]);
            $this->drawButton($context, $this->cameraEffectButton(), $entity->viewEffect->label());
        }
        $properties = self::scalarFields($entity);
        if ($properties !== []) {
            $label = match (true) {
                $entity instanceof CollisionObject3D => 'Physics',
                $entity instanceof MeshInstance3D => 'Visibility',
                $entity instanceof Light3D => 'Light',
                $entity instanceof AudioStreamPlayer => 'Audio',
                $entity instanceof AnimationPlayer => 'Playback',
                default => 'Particles',
            };
            Hud::drawBitmapText($context, $label, $left, $top + 373, 2, [151, 179, 216, 255]);
        }
        if ($entity instanceof AudioStreamPlayer) {
            foreach ($this->audioButtons($entity) as [$bounds, $label, $active]) {
                $this->drawButton($context, $bounds, $label, $active);
            }
        }
        foreach ($this->fields($entity) as [$property, $axis, $bounds]) {
            [$x, $y, $width] = $bounds;
            $editing = $this->field === [$entity, $property, $axis];
            self::rect($context, $bounds, $editing ? [39, 75, 115, 255] : [17, 23, 33, 255], 4);
            if ($axis === null) {
                Hud::drawBitmapText($context, $properties[$property], $left, $y + 8, 2, [149, 176, 218, 255]);
            } else {
                Hud::drawBitmapText($context, $axis, $x + 5, $y + 10, 1, [149, 176, 218, 255]);
            }
            $text = $editing ? $this->text : self::displayValue($entity, $property, $axis);
            $padding = $axis === null ? 7 : 15;
            $text = substr($text, -max(1, intdiv($width - $padding - 4, 8)));
            Hud::drawBitmapText($context, $text, $x + $padding, $y + 8, 2);
        }
        if ($entity->mesh !== null) {
            $this->drawButton($context, $this->materialButton(), $entity->material === null ? 'New Material' : 'Edit Material');
        } elseif (($label = self::animationLabel($entity)) !== null) {
            $this->drawButton($context, $this->materialButton(), $label);
        }
        if ($this->collisionLabel !== null) {
            $this->drawButton($context, $this->collisionButton($entity), $this->collisionLabel);
        }
        if ($entity instanceof Area3D && $this->editTriggers !== null) {
            $count = count($entity->triggerConnections());
            $this->drawButton($context, $this->triggerButton(), $count === 0 ? 'Trigger Connections' : "Trigger Connections ($count)");
        }
        if ($this->error !== '') {
            Hud::drawBitmapText($context, $this->error, $left, $top + $this->contentHeight - 19, 2, [239, 180, 116, 255]);
        }
    }

    private function insert(string $text): void
    {
        if ($text === '' || !preg_match('/\A[0-9eE+.\-]+\z/', $text)) {
            return;
        }
        $this->text = substr(($this->selectAll ? '' : $this->text) . $text, 0, 32);
        $this->selectAll = false;
        $this->changed = true;
    }

    private static function displayValue(Entity $entity, string $property, ?string $axis): string
    {
        $value = $axis === null ? $entity->{$property} : $entity->{$property}->{$axis};
        if ($property === 'rotation') {
            $value = rad2deg($value);
        }
        if (isset(self::COLLISION_FIELDS[$property])) {
            return (string) $value;
        }
        return sprintf('%.4g', $value);
    }

    /** @return iterable<array{string, ?string, array{int, int, int, int}}> */
    private function fields(Entity $entity): iterable
    {
        if ($entity instanceof CanvasLayer) {
            return;
        }
        $column = max(1, intdiv($this->width - $this->left() - 36, 3));
        foreach (self::GROUPS as $property => [, $offset]) {
            if ($property === 'scale' && $entity instanceof Camera) {
                continue;
            }
            foreach (self::AXES as $index => $axis) {
                yield [$property, $axis, [$this->left() + 12 + $index * ($column + 6), $this->contentTop() + $offset + 17, $column, 26]];
            }
        }
        $scalarTop = $entity instanceof AudioStreamPlayer ? 491 : 389;
        foreach (array_keys(self::scalarFields($entity)) as $index => $property) {
            $width = isset(self::COLLISION_FIELDS[$property]) ? 104 : 88;
            yield [$property, null, [$this->width - $width - 12, $this->contentTop() + $scalarTop + $index * 31, $width, 26]];
        }
    }

    /** @return array<string, string> */
    private static function scalarFields(Entity $entity): array
    {
        if ($entity instanceof AudioStreamPlayer) {
            $fields = ['volumeDb' => 'Volume dB', 'pitchScale' => 'Pitch Scale'];
            if ($entity instanceof AudioStreamPlayer2D || $entity instanceof AudioStreamPlayer3D) {
                $fields['maxDistance'] = 'Max Distance';
            }
            if ($entity instanceof AudioStreamPlayer3D) {
                $fields['unitSize'] = 'Unit Size';
            }
            return $fields;
        }
        if ($entity instanceof Light3D) {
            $fields = ['energy' => 'Energy', 'red' => 'Red', 'green' => 'Green', 'blue' => 'Blue'];
            return $fields + match ($entity->kind) {
                LightKind::Directional => [],
                LightKind::Omni => ['range' => 'Range'],
                LightKind::Spot => ['range' => 'Range', 'spotAngle' => 'Spot Angle Deg'],
            };
        }
        return match (true) {
            $entity instanceof RigidBody3D => self::RIGID_FIELDS + self::COLLISION_FIELDS,
            $entity instanceof CollisionObject3D => self::COLLISION_FIELDS,
            $entity instanceof MeshInstance3D => self::VISIBILITY_FIELDS,
            $entity instanceof GPUParticles3D => self::PARTICLE_FIELDS,
            $entity instanceof AnimationPlayer => ['speed' => 'Playback Speed', 'loopPoseInterval' => 'Loop Pose Interval'],
            default => [],
        };
    }

    /** @return array<string, array{array{int, int, int, int}, string, bool}> */
    private function audioButtons(AudioStreamPlayer $node): array
    {
        $x = $this->left() + 12;
        $width = max(1, $this->width - $x - 12);
        $y = $this->contentTop() + 389;
        $file = $node->streamPath;
        $bus = $this->audioBuses?->has($node->bus) === false ? AudioBuses::MASTER : $node->bus;
        $buttons = [
            'stream' => [[$x, $y, $file === null ? $width : max(1, $width - 64), 26], $file === null ? 'Choose Audio File' : basename($file), false],
            'bus' => [[$x, $y + 33, $width, 26], 'Bus / ' . $bus, false],
            'autoplay' => [[$x, $y + 66, 96, 26], 'Autoplay', $node->autoplay],
            'loop' => [[$x + 102, $y + 66, 62, 26], 'Loop', $node->loop],
        ];
        if ($file !== null) {
            $buttons['clear'] = [[$x + $width - 58, $y, 58, 26], 'Clear', false];
        }
        return $buttons;
    }

    private static function animationLabel(Entity $entity): ?string
    {
        return match (true) {
            $entity instanceof AnimationPlayer => 'Open Timeline',
            $entity instanceof AnimationTree => 'Open Animation Graph',
            $entity instanceof Bone3D => 'Capture Rest Pose',
            default => null,
        };
    }

    private function left(): int
    {
        return max(0, $this->width - self::WIDTH);
    }

    private function maxScroll(): int
    {
        $height = $this->contentHeight + ($this->hasNodeTools ? 34 : 0);
        return max(0, $height - max(0, $this->height - $this->top - self::HEADER));
    }

    private function nodeToolsButton(): array
    {
        $x = $this->left() + 12;
        return [$x, $this->contentTop() + $this->contentHeight - 5, max(1, $this->width - $x - 12), 29];
    }

    private function contentTop(): int
    {
        return $this->top + self::HEADER - (int) round($this->scroll);
    }

    /** @return array{int, int, int, int} */
    private function parentButton(): array
    {
        return [$this->left() + 12, $this->contentTop() + 79, max(1, $this->width - $this->left() - 24), 30];
    }

    /** @return array{int, int, int, int} */
    private function scriptButton(Entity $entity): array
    {
        $right = $entity->hasScript() ? $this->clearScriptButton()[0] - 6 : $this->width - 12;
        $left = $this->left() + 12;

        return [$left, $this->contentTop() + 137, max(1, $right - $left), 26];
    }

    /** @return array{int, int, int, int} */
    private function groupsButton(): array
    {
        $left = $this->left() + 12;
        return [$left, $this->contentTop() + 184, max(1, $this->width - $left - 12), 26];
    }

    /** @return array{int, int, int, int} */
    private function cameraEffectButton(): array
    {
        $left = $this->left() + 12;
        return [$left, $this->contentTop() + 337, max(1, $this->width - $left - 12), 26];
    }

    /** @return array{int, int, int, int} */
    private function overlayButton(): array
    {
        $left = $this->left() + 12;
        return [$left, $this->contentTop() + 221, max(1, $this->width - $left - 12), 30];
    }

    /** @return array{int, int, int, int} */
    private function sourceButton(): array
    {
        return [$this->width - 86, $this->contentTop() + 27, 74, 24];
    }

    /** @return array{int, int, int, int} */
    private function materialButton(): array
    {
        $left = $this->left() + 12;
        return [$left, $this->contentTop() + $this->contentHeight - 63, max(1, $this->width - $left - 12), 26];
    }

    /** @return array{int, int, int, int} */
    private function collisionButton(Entity $entity): array
    {
        $bounds = $this->materialButton();
        if ($entity->mesh !== null) {
            $bounds[1] -= 36;
        }
        return $bounds;
    }

    /** @return array{int, int, int, int} */
    private function triggerButton(): array
    {
        $left = $this->left() + 12;
        return [$left, $this->contentTop() + $this->contentHeight - 55, max(1, $this->width - $left - 12), 26];
    }

    /** @return array{int, int, int, int} */
    private function clearScriptButton(): array
    {
        return [$this->width - 68, $this->contentTop() + 137, 56, 26];
    }

    /** @return array{int, int, int, int} */
    private function tab(bool $lighting): array
    {
        return [$this->left() + ($lighting ? 116 : 8), $this->top + 7, $lighting ? 91 : 101, 26];
    }

    /** @return array{int, int, int, int} */
    private function openButton(): array
    {
        return [max(0, $this->width - 114), $this->top + 8, 102, 28];
    }

    /** @return array{int, int, int, int} */
    private function closeButton(): array
    {
        return [max(0, $this->width - 36), $this->top + 7, 26, 26];
    }

    /** @param array{int, int, int, int} $bounds */
    private function drawButton(VGContext $context, array $bounds, string $label, bool $active = false): void
    {
        [$x, $y, $width, $height] = $bounds;
        $length = max(1, intdiv($width - 12, 8));
        if (strlen($label) > $length) {
            $label = substr($label, 0, max(1, $length - 2)) . ($length > 2 ? '..' : '');
        }
        self::rect($context, $bounds, $active ? [43, 75, 116, 255] : [48, 56, 70, 255], 4);
        Hud::drawBitmapText($context, $label, $x + intdiv($width - strlen($label) * 8 + 2, 2), $y + intdiv($height - 10, 2), 2);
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
        $context->beginPath();
        $context->roundedRect(...[...$bounds, $radius]);
        $context->fillColori(...$color);
        $context->fill();
    }
}
