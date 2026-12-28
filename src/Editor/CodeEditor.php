<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Project\PhpSource;
use GameEngine\Rendering\Hud;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal In-editor source authoring with a language-specific validator. */
final class CodeEditor
{
    private const ROW_HEIGHT = 20;
    private const CODE_LEFT = 62;
    private const CODE_TOP = 56;
    private const STATUS_HEIGHT = 30;
    private const FONT_SIZE = 14;
    private const COLORS = [
        'text' => [218, 228, 240, 255],
        'comment' => [140, 164, 155, 255],
        'keyword' => [197, 158, 255, 255],
        'variable' => [140, 202, 241, 255],
        'literal' => [233, 192, 133, 255],
    ];

    private readonly CodeBuffer $buffer;
    private readonly string $original;
    private int $firstLine = 0;
    private int $firstColumn = 0;
    private float $letterWidth = 8.0;
    private ?int $font = null;
    private string $message = '';
    private bool $error = false;
    private bool $dragging = false;
    private string $highlightedSource = '';
    /** @var list<list<array{string, string}>> */
    private array $syntaxLines = [];

    /** @param Closure(string): void $apply @param (Closure(string): void)|null $validate */
    public function __construct(
        private readonly string $title,
        string $source,
        private readonly Closure $apply,
        private readonly string $language = 'PHP',
        private readonly ?Closure $validate = null,
    ) {
        $this->buffer = new CodeBuffer($source);
        $this->original = $this->buffer->text();
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if (!$input->isFocused()) {
            $this->dragging = false;
            return false;
        }
        $rows = $this->visibleRows($height);
        $columns = $this->visibleColumns($width);
        if ($input->scrollY() !== 0.0) {
            $scroll = $this->firstLine - (int) round($input->scrollY() * 3);
            $this->firstLine = max(0, min($scroll, substr_count($this->buffer->text(), "\n") + 1 - $rows));
        }
        foreach ($input->events() as $event) {
            if (isset($event['text'])) {
                $this->buffer->insert($event['text']);
                $this->message = '';
                $this->error = false;
                $this->reveal($rows, $columns);
            } elseif (isset($event['key'])) {
                $key = $event['key'];
                $mods = $event['modifiers'];
                $command = ($mods & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0;
                if ($key === GLFW_KEY_ESCAPE) {
                    if (!$this->changed()) {
                        return true;
                    }
                    $this->message = 'Apply or discard your changes.';
                    $this->error = false;
                } elseif ($command && $key === GLFW_KEY_S) {
                    return $this->save();
                } else {
                    $source = $this->buffer->text();
                    $this->handleKey($input, $key, $mods, $rows);
                    if ($this->buffer->text() !== $source) {
                        $this->message = '';
                        $this->error = false;
                    }
                    $this->reveal($rows, $columns);
                }
            } elseif (($event['button'] ?? null) === GLFW_MOUSE_BUTTON_LEFT) {
                if ($event['action'] === GLFW_RELEASE) {
                    $this->dragging = false;
                    continue;
                }
                $x = $event['x'];
                $y = $event['y'];
                foreach ($this->buttons($width) as $label => [$left, $top, $buttonWidth, $buttonHeight]) {
                    if ($x >= $left && $x < $left + $buttonWidth && $y >= $top && $y < $top + $buttonHeight) {
                        if ($label === 'Apply') {
                            return $this->save();
                        }
                        if ($label === 'Check') {
                            $this->check();
                        } else {
                            return true;
                        }
                    }
                }
                if ($y >= self::CODE_TOP && $y < $height - self::STATUS_HEIGHT) {
                    $this->dragging = true;
                    $shift = $input->isDown(GLFW_KEY_LEFT_SHIFT) || $input->isDown(GLFW_KEY_RIGHT_SHIFT);
                    $this->placeCaret($x, $y, $shift);
                }
            }
        }
        if ($this->dragging && $input->isMouseDown(GLFW_MOUSE_BUTTON_LEFT)) {
            [$x, $y] = $input->cursorPosition();
            $this->placeCaret($x, $y, true);
            $this->reveal($rows, $columns);
        }

        return false;
    }

    private function handleKey(Input $input, int $key, int $mods, int $rows): void
    {
        $extend = ($mods & GLFW_MOD_SHIFT) !== 0;
        $command = ($mods & (GLFW_MOD_SUPER | GLFW_MOD_CONTROL)) !== 0;
        if ($command) {
            switch ($key) {
                case GLFW_KEY_A:
                    $this->buffer->selectAll();
                    return;
                case GLFW_KEY_C:
                case GLFW_KEY_X:
                    $selection = $this->buffer->selectedText();
                    if ($selection !== '') {
                        $input->setClipboardText($selection);
                        if ($key === GLFW_KEY_X) {
                            $this->buffer->insert('');
                        }
                    }
                    return;
                case GLFW_KEY_V:
                    $paste = $input->clipboardText();
                    if ($paste !== '') {
                        $this->buffer->insert($paste);
                    }
                    return;
                case GLFW_KEY_Z:
                case GLFW_KEY_Y:
                    $this->buffer->history($extend || $key === GLFW_KEY_Y);
                    return;
            }
        }

        [$row, $column] = $this->buffer->coordinates();
        match ($key) {
            GLFW_KEY_LEFT, GLFW_KEY_RIGHT => $this->buffer->moveHorizontal($key === GLFW_KEY_RIGHT, $extend),
            GLFW_KEY_UP => $this->buffer->moveTo($row - 1, $column, $extend),
            GLFW_KEY_DOWN => $this->buffer->moveTo($row + 1, $column, $extend),
            GLFW_KEY_PAGE_UP => $this->buffer->moveTo($row - $rows, $column, $extend),
            GLFW_KEY_PAGE_DOWN => $this->buffer->moveTo($row + $rows, $column, $extend),
            GLFW_KEY_HOME, GLFW_KEY_END => $this->buffer->moveBoundary($key === GLFW_KEY_END, $command, $extend),
            GLFW_KEY_BACKSPACE, GLFW_KEY_DELETE => $this->buffer->delete($key === GLFW_KEY_BACKSPACE),
            GLFW_KEY_TAB => $this->buffer->insert('    '),
            GLFW_KEY_ENTER, GLFW_KEY_KP_ENTER => $this->buffer->newline(),
            default => null,
        };
    }

    private function placeCaret(float $x, float $y, bool $extend): void
    {
        $row = $this->firstLine + (int) floor(($y - self::CODE_TOP) / self::ROW_HEIGHT);
        $column = $this->firstColumn + (int) round(($x - self::CODE_LEFT) / $this->letterWidth);
        $this->buffer->moveTo($row, $column, $extend);
    }

    private function reveal(int $rows, int $columns): void
    {
        [$row, $column] = $this->buffer->coordinates();
        $this->firstLine = min($row, max($this->firstLine, $row - $rows + 1));
        $this->firstColumn = min($column, max($this->firstColumn, $column - $columns + 1));
    }

    private function changed(): bool
    {
        return $this->buffer->text() !== $this->original;
    }

    private function check(): void
    {
        try {
            ($this->validate ?? PhpSource::check(...))($this->buffer->text());
            $this->message = $this->language . ' check passed';
            $this->error = false;
        } catch (RuntimeException $exception) {
            $this->message = $exception->getMessage();
            $this->error = true;
        }
    }

    private function save(): bool
    {
        $this->check();
        if ($this->error) {
            return false;
        }
        try {
            ($this->apply)($this->buffer->text());
            return true;
        } catch (RuntimeException $exception) {
            $this->message = $exception->getMessage();
            $this->error = true;
            return false;
        }
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        self::rect($context, 0, 0, $width, $height, [20, 24, 33, 255]);
        self::rect($context, 0, 0, $width, self::CODE_TOP, [34, 40, 53, 255]);
        self::rect($context, 0, self::CODE_TOP, 52, $height - self::CODE_TOP, [27, 33, 45, 255]);
        $font = $this->font ??= self::loadFont($context);
        if ($font >= 0) {
            $context->fontFaceId($font);
            $context->fontSize(self::FONT_SIZE);
            $this->letterWidth = max(1.0, $context->textBounds(0, 0, '00000000') / 8.0);
        }
        $context->save();
        $context->scissor(12, 0, max(1, $width - 360), self::CODE_TOP);
        $this->text($context, $this->language . '  /  ' . $this->title . ($this->changed() ? ' *' : ''), 18, 31, self::COLORS['text']);
        $context->restore();
        foreach ($this->buttons($width) as $label => [$x, $y, $w, $h]) {
            $color = $label === 'Apply' ? [43, 92, 155, 255] : [49, 58, 74, 255];
            self::rect($context, $x, $y, $w, $h, $color);
            $this->text($context, $label, $x + 10, $y + 19, self::COLORS['text']);
        }

        $this->drawSource($context, $width, $height);
        $statusY = max(self::CODE_TOP, $height - self::STATUS_HEIGHT);
        self::rect($context, 0, $statusY, $width, self::STATUS_HEIGHT, [34, 40, 53, 255]);
        [$row, $column] = $this->buffer->coordinates();
        $status = $this->message !== '' ? $this->message : 'Line ' . ($row + 1) . '   Column ' . ($column + 1);
        $this->text($context, $status, 14, $statusY + 20, $this->error ? [255, 171, 154, 255] : [170, 187, 207, 255]);
    }

    private function drawSource(VGContext $context, int $width, int $height): void
    {
        $lines = explode("\n", $this->buffer->text());
        $this->highlight();
        [$caretLine, $caretColumn] = $this->buffer->coordinates();
        [$selectedStart, $selectedEnd] = $this->buffer->selection();
        $offset = 0;
        $bottom = min(count($lines), $this->firstLine + $this->visibleRows($height));
        $codeHeight = max(0, $height - self::CODE_TOP - self::STATUS_HEIGHT);
        $context->save();
        $context->scissor(0, self::CODE_TOP, $width, $codeHeight);
        for ($line = 0; $line < $bottom; ++$line) {
            $source = $lines[$line];
            $end = $offset + strlen($source);
            if ($line >= $this->firstLine) {
                $y = self::CODE_TOP + ($line - $this->firstLine) * self::ROW_HEIGHT;
                $this->text($context, (string) ($line + 1), 12, $y + 15, [128, 146, 170, 255]);
                $context->save();
                $context->intersectScissor(52, self::CODE_TOP, max(0, $width - 52), $codeHeight);
                $x = self::CODE_LEFT - $this->firstColumn * $this->letterWidth;
                $from = max($offset, $selectedStart);
                $to = min($end + 1, $selectedEnd);
                if ($from < $to) {
                    $startColumn = CodeBuffer::columns(substr($source, 0, $from - $offset));
                    $span = CodeBuffer::columns(substr($source . ' ', $from - $offset, $to - $from));
                    self::rect($context, $x + $startColumn * $this->letterWidth, $y, $span * $this->letterWidth, self::ROW_HEIGHT, [49, 78, 118, 255]);
                }
                $textX = $x;
                foreach ($this->syntaxLines[$line] ?? [] as [$part, $color]) {
                    $this->text($context, str_replace("\t", '    ', $part), $textX, $y + 15, self::COLORS[$color]);
                    $textX += CodeBuffer::columns($part) * $this->letterWidth;
                }
                if ($line === $caretLine) {
                    self::rect($context, $x + $caretColumn * $this->letterWidth, $y + 2, 1, 16, [216, 235, 255, 255]);
                }
                $context->restore();
            }
            $offset = $end + 1;
        }
        $context->restore();
    }

    private function highlight(): void
    {
        $source = $this->buffer->text();
        if ($source === $this->highlightedSource) {
            return;
        }
        $this->highlightedSource = $source;
        $this->syntaxLines = [];
        if ($this->language !== 'PHP') {
            $this->syntaxLines = array_map(static fn (string $line): array => [[$line, 'text']], explode("\n", $source));
            return;
        }
        $row = 0;
        foreach (token_get_all($source) as $token) {
            [$kind, $text] = is_array($token) ? $token : [0, $token];
            $color = match ($kind) {
                T_COMMENT, T_DOC_COMMENT => 'comment',
                T_VARIABLE => 'variable',
                T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_LNUMBER, T_DNUMBER => 'literal',
                T_OPEN_TAG, T_CLOSE_TAG, T_USE, T_RETURN, T_FUNCTION, T_STATIC, T_IF, T_ELSE, T_FOREACH,
                T_AS, T_NEW, T_CLASS, T_DECLARE, T_PUBLIC, T_PRIVATE, T_THROW, T_NULLSAFE_OBJECT_OPERATOR => 'keyword',
                default => 'text',
            };
            foreach (explode("\n", $text) as $line => $part) {
                if ($line > 0) {
                    ++$row;
                }
                if ($part !== '') {
                    $this->syntaxLines[$row][] = [$part, $color];
                }
            }
        }
    }

    /** @return array<string, array{int, int, int, int}> */
    private function buttons(int $width): array
    {
        return [
            'Check' => [$width - 324, 15, 62, 28],
            'Apply' => [$width - 254, 15, 66, 28],
            ($this->changed() ? 'Discard' : 'Close') => [$width - 180, 15, 78, 28],
        ];
    }

    private function visibleRows(int $height): int
    {
        return max(1, intdiv($height - self::CODE_TOP - self::STATUS_HEIGHT, self::ROW_HEIGHT));
    }

    private function visibleColumns(int $width): int
    {
        return max(1, (int) floor(($width - self::CODE_LEFT - 12) / $this->letterWidth));
    }

    private static function loadFont(VGContext $context): int
    {
        $existing = $context->findFont('php-editor');
        if ($existing >= 0) {
            return $existing;
        }
        $windows = getenv('SystemRoot') ?: 'C:\\Windows';
        foreach ([
            '/System/Library/Fonts/Supplemental/Andale Mono.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
            '/usr/share/fonts/truetype/liberation2/LiberationMono-Regular.ttf',
            $windows . '\\Fonts\\consola.ttf',
        ] as $path) {
            if (is_file($path) && ($font = $context->createFont('php-editor', $path)) >= 0) {
                return $font;
            }
        }

        return -1;
    }

    /** @param array{int, int, int, int} $color */
    private function text(VGContext $context, string $text, float $x, float $baseline, array $color): void
    {
        if ($this->font >= 0) {
            $context->fillColori(...$color);
            $context->text($x, $baseline, $text);
        } else {
            Hud::drawBitmapText($context, $text, (int) $x, (int) $baseline - 10, 2, $color);
        }
    }

    /** @param array{int, int, int, int} $color */
    private static function rect(VGContext $context, float $x, float $y, float $w, float $h, array $color): void
    {
        $context->beginPath();
        $context->rect($x, $y, $w, max(0.0, $h));
        $context->fillColori(...$color);
        $context->fill();
    }
}
