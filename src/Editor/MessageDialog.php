<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Rendering\Hud;
use GL\VectorGraphics\VGContext;

/** @internal A scrollable message or destructive action confirmation. */
final class MessageDialog
{
    private const LINE_HEIGHT = 18;
    private int $firstLine = 0;
    private int $columns = 0;
    private array $lines = [];
    private bool $copied = false;

    /** @param (Closure(): void)|null $confirm */
    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly ?Closure $confirm = null,
    ) {
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if (!$input->isFocused()) {
            return false;
        }
        [$x, $y, $w, $rows] = $this->layout($width, $height);
        $lastLine = max(0, count($this->lines) - $rows);
        $this->firstLine = max(0, min($lastLine, $this->firstLine - (int) round($input->scrollY() * 3)));
        $buttons = $this->buttons($x, $y, $w, $rows);
        foreach ($input->events() as $event) {
            if (isset($event['key'])) {
                $key = $event['key'];
                if ($key === GLFW_KEY_ESCAPE) {
                    return true;
                }
                if ($key === GLFW_KEY_ENTER || $key === GLFW_KEY_KP_ENTER) {
                    if ($this->confirm !== null) {
                        ($this->confirm)();
                    }
                    return true;
                }
                if ($this->confirm === null && $key === GLFW_KEY_C
                    && ($event['modifiers'] & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0) {
                    $this->copy($input);
                }
                $this->firstLine = max(0, min($lastLine, match ($key) {
                    GLFW_KEY_UP => $this->firstLine - 1,
                    GLFW_KEY_DOWN => $this->firstLine + 1,
                    GLFW_KEY_PAGE_UP => $this->firstLine - $rows,
                    GLFW_KEY_PAGE_DOWN => $this->firstLine + $rows,
                    GLFW_KEY_HOME => 0,
                    GLFW_KEY_END => $lastLine,
                    default => $this->firstLine,
                }));
                continue;
            }
            if (($event['button'] ?? null) !== GLFW_MOUSE_BUTTON_LEFT || $event['action'] !== GLFW_PRESS) {
                continue;
            }
            foreach ($buttons as $action => [$bounds]) {
                if (!AnimationUi::hit($bounds, $event['x'], $event['y'])) {
                    continue;
                }
                if ($action === 'copy') {
                    $this->copy($input);
                    return false;
                }
                if ($action === 'delete') {
                    ($this->confirm)();
                }
                return true;
            }
        }
        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$x, $y, $w, $rows] = $this->layout($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $x, $y, $w, 98 + $rows * self::LINE_HEIGHT, AnimationUi::PANEL, 6);
        AnimationUi::text($context, $this->title, $x + 14, $y + 16, $w - 28);
        $bodyY = $y + 36;
        $bodyHeight = $rows * self::LINE_HEIGHT + 10;
        AnimationUi::rect($context, $x + 12, $bodyY, $w - 24, $bodyHeight, AnimationUi::BODY, 4);
        $context->save();
        $context->scissor($x + 16, $bodyY, $w - 36, $bodyHeight);
        $font = InterfaceFont::systemFace($context, monospace: true);
        if ($font < 0) {
            $font = InterfaceFont::systemFace($context);
        }
        foreach (array_slice($this->lines, $this->firstLine, $rows) as $row => $line) {
            $top = $bodyY + 7 + $row * self::LINE_HEIGHT;
            if ($font >= 0) {
                InterfaceFont::drawText($context, $font, $line, $x + 20, $top, 2, AnimationUi::TEXT);
            } else {
                Hud::drawBitmapText($context, $line, $x + 20, $top, 2, AnimationUi::TEXT);
            }
        }
        $context->restore();
        $lineCount = count($this->lines);
        if ($lineCount > $rows) {
            $trackHeight = $bodyHeight - 8;
            $thumbHeight = max(8, $trackHeight * $rows / $lineCount);
            $thumbY = $bodyY + 4 + ($trackHeight - $thumbHeight) * $this->firstLine / ($lineCount - $rows);
            AnimationUi::rect($context, $x + $w - 18, $thumbY, 3, $thumbHeight, AnimationUi::MUTED, 1);
        }
        foreach ($this->buttons($x, $y, $w, $rows) as $action => [$bounds, $label]) {
            AnimationUi::button($context, $bounds, $label, $action === 'delete' || $label === 'Close');
        }
    }

    private function copy(Input $input): void
    {
        $input->setClipboardText($this->message);
        $this->copied = true;
    }

    /** @return array{int, int, int, int} */
    private function layout(int $width, int $height): array
    {
        $w = min($this->confirm === null ? 960 : 640, max(1, $width - 24));
        $columns = max(1, intdiv($w - 42, 8));
        if ($this->columns !== $columns) {
            $this->columns = $columns;
            $this->lines = [];
            foreach (explode("\n", str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $this->message)) as $line) {
                // Wrap at spaces when possible while retaining long paths and indentation.
                $units = preg_match('//u', $line) === 1 ? 'u' : '';
                preg_match_all('/.{1,' . $columns . '}(?= |$)|.{1,' . $columns . '}/' . $units, $line, $parts);
                array_push($this->lines, ...($parts[0] ?: ['']));
            }
        }
        $rows = max(1, min(max(4, count($this->lines)), intdiv(max(0, $height - 122), self::LINE_HEIGHT)));
        $this->firstLine = min($this->firstLine, max(0, count($this->lines) - $rows));
        return [intdiv($width - $w, 2), max(0, intdiv($height - 98 - $rows * self::LINE_HEIGHT, 2)), $w, $rows];
    }

    private function buttons(int $x, int $y, int $w, int $rows): array
    {
        $bottom = $y + 56 + $rows * self::LINE_HEIGHT;
        return $this->confirm === null ? [
            'copy' => [[$x + 12, $bottom, 100, 30], $this->copied ? 'Copied' : 'Copy Error'],
            'close' => [[$x + $w - 84, $bottom, 72, 30], 'Close'],
        ] : [
            'close' => [[$x + 12, $bottom, 78, 30], 'Cancel'],
            'delete' => [[$x + $w - 126, $bottom, 114, 30], 'Delete Scene'],
        ];
    }
}
