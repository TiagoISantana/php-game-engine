<?php

declare(strict_types=1);

namespace GameEngine\Editor;

/** @internal Text and cursor state for the PHP editor. */
final class CodeBuffer
{
    private string $text;
    private int $cursor = 0;
    private int $anchor = 0;
    /** @var list<array{string, int, int}> */
    private array $undo = [];
    /** @var list<array{string, int, int}> */
    private array $redo = [];

    public function __construct(string $source)
    {
        $this->text = self::newlines($source);
    }

    public function text(): string
    {
        return $this->text;
    }

    /** @return array{int, int} Byte offsets in document order. */
    public function selection(): array
    {
        return [min($this->cursor, $this->anchor), max($this->cursor, $this->anchor)];
    }

    public function selectedText(): string
    {
        [$start, $end] = $this->selection();
        return substr($this->text, $start, $end - $start);
    }

    public function selectAll(): void
    {
        $this->anchor = 0;
        $this->cursor = strlen($this->text);
    }

    public function insert(string $text): void
    {
        [$start, $end] = $this->selection();
        $this->replace($start, $end, self::newlines($text));
    }

    public function delete(bool $backwards): void
    {
        [$start, $end] = $this->selection();
        if ($start === $end) {
            if ($backwards) {
                $start = $this->previous($start);
            } else {
                $end = $this->next($end);
            }
        }
        $this->replace($start, $end, '');
    }

    public function newline(): void
    {
        $start = $this->lineStart();
        $line = substr($this->text, $start, $this->cursor - $start);
        $indent = substr($line, 0, strspn($line, " \t"));
        $this->insert("\n" . $indent);
    }

    public function moveHorizontal(bool $forward, bool $extend): void
    {
        [$start, $end] = $this->selection();
        $offset = $extend || $start === $end
            ? ($forward ? $this->next($this->cursor) : $this->previous($this->cursor))
            : ($forward ? $end : $start);
        $this->move($offset, $extend);
    }

    public function moveBoundary(bool $end, bool $document, bool $extend): void
    {
        if ($document) {
            $this->move($end ? strlen($this->text) : 0, $extend);
            return;
        }
        $this->move($end ? $this->lineEnd() : $this->lineStart(), $extend);
    }

    /** @return array{int, int} Zero-based line and visual column. */
    public function coordinates(): array
    {
        $start = $this->lineStart();
        return [substr_count(substr($this->text, 0, $start), "\n"), self::columns(substr($this->text, $start, $this->cursor - $start))];
    }

    public function moveTo(int $row, int $column, bool $extend): void
    {
        $lines = explode("\n", $this->text);
        $row = max(0, min($row, count($lines) - 1));
        $start = 0;
        for ($index = 0; $index < $row; ++$index) {
            $start += strlen($lines[$index]) + 1;
        }
        $end = $start + strlen($lines[$row]);
        $offset = $start;
        $visual = 0;
        while ($offset < $end && $visual < $column) {
            $width = $this->text[$offset] === "\t" ? 4 : 1;
            if ($visual + $width / 2 > $column) {
                break;
            }
            $visual += $width;
            $offset = $this->next($offset);
        }
        $this->move($offset, $extend);
    }

    public function history(bool $redo): void
    {
        $entry = $redo ? array_pop($this->redo) : array_pop($this->undo);
        if ($entry === null) {
            return;
        }
        $current = [$this->text, $this->cursor, $this->anchor];
        if ($redo) {
            $this->undo[] = $current;
        } else {
            $this->redo[] = $current;
        }
        [$this->text, $this->cursor, $this->anchor] = $entry;
    }

    public static function columns(string $line): int
    {
        return strlen(preg_replace('/[\x80-\xbf]/', '', str_replace("\t", '    ', $line)) ?? '');
    }

    private function lineStart(): int
    {
        $previous = strrpos(substr($this->text, 0, $this->cursor), "\n");
        return $previous === false ? 0 : $previous + 1;
    }

    private function lineEnd(): int
    {
        $next = strpos($this->text, "\n", $this->cursor);
        return $next === false ? strlen($this->text) : $next;
    }

    private function previous(int $offset): int
    {
        $offset = max(0, $offset - 1);
        while ($offset > 0 && (ord($this->text[$offset]) & 0xc0) === 0x80) {
            --$offset;
        }
        return $offset;
    }

    private function next(int $offset): int
    {
        $end = strlen($this->text);
        $offset = min($end, $offset + 1);
        while ($offset < $end && (ord($this->text[$offset]) & 0xc0) === 0x80) {
            ++$offset;
        }
        return $offset;
    }

    private function move(int $offset, bool $extend): void
    {
        $this->cursor = $offset;
        if (!$extend) {
            $this->anchor = $offset;
        }
    }

    private function replace(int $start, int $end, string $text): void
    {
        if ($start === $end && $text === '') {
            return;
        }
        $this->undo[] = [$this->text, $this->cursor, $this->anchor];
        if (count($this->undo) > 100) {
            array_shift($this->undo);
        }
        $this->redo = [];
        $this->text = substr_replace($this->text, $text, $start, $end - $start);
        $this->move($start + strlen($text), false);
    }

    private static function newlines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
