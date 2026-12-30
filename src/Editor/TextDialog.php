<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Rendering\Hud;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Keyboard and clipboard entry for a single line. */
final class TextDialog
{
    public string $error = '';
    private bool $selectAll = true;
    private ?MessageDialog $details = null;

    /** @param Closure(string): void $submitPath */
    public function __construct(
        private readonly string $title,
        private readonly string $description,
        private readonly string $button,
        private readonly Closure $submitPath,
        private string $path = '',
        private readonly string $notice = '',
        private readonly string $placeholder = 'Type or paste a path',
        private readonly ?string $errorTitle = null,
    ) {
    }

    /** Returns whether the dialog is ready to close. */
    public function update(Input $input, int $width, int $height): bool
    {
        if ($this->details !== null) {
            if ($this->details->update($input, $width, $height)) {
                $this->details = null;
            }
            return false;
        }
        if (!$input->isFocused()) {
            return false;
        }
        foreach ($input->events() as $event) {
            if (isset($event['text'])) {
                $this->insert($event['text']);
                continue;
            }
            if (isset($event['key'])) {
                $key = $event['key'];
                $command = ($event['modifiers'] & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0;
                if ($key === GLFW_KEY_ESCAPE) {
                    return true;
                }
                if ($key === GLFW_KEY_ENTER || $key === GLFW_KEY_KP_ENTER) {
                    return $this->submit();
                }
                if ($command && $key === GLFW_KEY_V) {
                    $this->insert(trim($input->clipboardText()));
                } elseif ($command && $key === GLFW_KEY_A) {
                    $this->selectAll = true;
                } elseif ($key === GLFW_KEY_BACKSPACE || ($key === GLFW_KEY_DELETE && $this->selectAll)) {
                    $this->path = $this->selectAll ? '' : (preg_replace('/.$/us', '', $this->path) ?? '');
                    $this->selectAll = false;
                    $this->error = '';
                }
                continue;
            }
            if (($event['button'] ?? null) === GLFW_MOUSE_BUTTON_LEFT && $event['action'] === GLFW_PRESS) {
                [$panelX, $panelY, $panelWidth] = $this->panel($width, $height);
                $x = $event['x'] - $panelX;
                $y = $event['y'] - $panelY;
                if ($y >= 120 && $y < 150) {
                    if ($x >= $panelWidth - 102 && $x < $panelWidth - 12) {
                        return $this->submit();
                    }
                    if ($x >= 12 && $x < 94) {
                        return true;
                    }
                }
                if ($x >= 12 && $x < $panelWidth - 12 && $y >= 56 && $y < 88) {
                    $this->selectAll = false;
                }
            }
        }

        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        self::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        [$left, $top, $panelWidth] = $this->panel($width, $height);
        $context->save();
        $context->scissor($left, $top, $panelWidth, 162);
        self::rect($context, $left, $top, $panelWidth, 162, [33, 39, 50, 255], 7);
        Hud::drawBitmapText($context, $this->title, $left + 12, $top + 13, 2);
        Hud::drawBitmapText($context, $this->description, $left + 12, $top + 36, 2, [179, 194, 216, 255]);
        self::rect($context, $left + 12, $top + 56, max(1, $panelWidth - 24), 32, [17, 23, 34, 255], 4);
        $limit = max(1, intdiv($panelWidth - 40, 8));
        $path = $this->path === '' ? '' : substr($this->path, -$limit);
        if ($this->selectAll && $path !== '') {
            self::rect($context, $left + 18, $top + 64, strlen($path) * 8 + 4, 16, [49, 82, 132, 255], 2);
        }
        Hud::drawBitmapText($context, $path === '' ? $this->placeholder : $path, $left + 20, $top + 67, 2,
            $path === '' ? [151, 164, 187, 255] : [235, 242, 255, 255]);
        if (!$this->selectAll && $path !== '') {
            self::rect($context, $left + 20 + strlen($path) * 8, $top + 65, 1, 14, [206, 223, 250, 255]);
        }

        $notice = $this->error !== '' ? $this->error : $this->notice;
        if ($notice !== '') {
            Hud::drawBitmapText($context, $notice, $left + 12, $top + 99, 2, [239, 180, 116, 255]);
        }
        self::rect($context, $left + 12, $top + 120, 82, 30, [53, 62, 76, 255], 4);
        Hud::drawBitmapText($context, 'Cancel', $left + 29, $top + 130, 2);
        self::rect($context, $left + $panelWidth - 102, $top + 120, 90, 30, [45, 91, 151, 255], 4);
        Hud::drawBitmapText($context, $this->button,
            $left + $panelWidth - 102 + intdiv(92 - strlen($this->button) * 8, 2), $top + 130, 2);
        $context->restore();
        $this->details?->draw($context, $width, $height);
    }

    private function submit(): bool
    {
        try {
            ($this->submitPath)(trim($this->path));
            return true;
        } catch (RuntimeException $exception) {
            if ($this->errorTitle === null) {
                $this->error = $exception->getMessage();
            } else {
                $this->details = new MessageDialog($this->errorTitle, $exception->getMessage());
            }
            return false;
        }
    }

    private function insert(string $text): void
    {
        $this->path = ($this->selectAll ? '' : $this->path) . $text;
        $this->selectAll = false;
        $this->error = '';
    }

    /** @return array{int, int, int} */
    private function panel(int $width, int $height): array
    {
        $panelWidth = min(520, max(1, $width - 24));
        return [intdiv($width - $panelWidth, 2), max(0, intdiv($height - 162, 2)), $panelWidth];
    }

    /** @param array{int, int, int, int} $color */
    private static function rect(VGContext $context, int $x, int $y, int $w, int $h, array $color, int $radius = 0): void
    {
        $context->beginPath();
        $context->roundedRect($x, $y, $w, $h, $radius);
        $context->fillColori(...$color);
        $context->fill();
    }
}
