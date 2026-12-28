<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use GameEngine\Project\AssetPath;
use GameEngine\Project\ProjectFileImporter;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal The active project's file browser in the left dock. */
final class FileSystemPanel
{
    private const ROW = 24;
    private const LIST_OFFSET = 65;
    private const DOUBLE_CLICK_SECONDS = 0.45;
    private const DOUBLE_CLICK_RADIUS = 6.0;

    private ?string $root = null;
    private ?string $directory = null;
    /** @var list<array{name: string, path: string, folder: bool}> */
    private array $entries = [];
    private ?string $selected = null;
    /** @var array{string, float, float, float}|null */
    private ?array $lastPhpClick = null;
    private int $scroll = 0;
    private int $width = 0;
    private int $top = 0;
    private int $height = 0;
    private bool $readable = true;

    public function setProject(?string $directory): void
    {
        $this->root = $directory;
        $this->browse($directory);
    }

    public function layout(int $width, int $top, int $height): void
    {
        $this->width = $width;
        $this->top = $top;
        $this->height = $height;
        $this->clampScroll();
    }

    public function capturesPointer(float $x, float $y): bool
    {
        return AnimationUi::hit([0, $this->top, $this->width, $this->height], $x, $y);
    }

    public function scroll(float $wheel): void
    {
        $this->cancelClick();
        $this->scroll -= (int) round($wheel * self::ROW);
        $this->clampScroll();
    }

    public function refreshCurrentFolder(): void
    {
        $this->refresh();
    }

    public function fileAt(float $x, float $y): ?string
    {
        $entry = $this->entryAt($x, $y);
        return $entry === null || $entry['folder'] ? null : $entry['path'];
    }

    public function press(float $x, float $y): void
    {
        if ($this->directory === null) {
            return;
        }
        if (AnimationUi::hit($this->refreshButton(), $x, $y)) {
            $this->refresh();
            return;
        }
        if ($this->directory !== $this->root && AnimationUi::hit($this->upButton(), $x, $y)) {
            $this->browse(dirname($this->directory));
            return;
        }
        $entry = $this->entryAt($x, $y);
        if ($entry !== null && $entry['folder']) {
            $this->browse($entry['path']);
        } else {
            $this->selected = $entry['path'] ?? null;
            if ($this->selected !== ($this->lastPhpClick[0] ?? null)) {
                $this->cancelClick();
            }
        }
    }

    public function releaseFile(string $path, float $x, float $y, float $time): bool
    {
        $previous = $this->lastPhpClick;
        $this->cancelClick();
        if ($this->fileAt($x, $y) !== $path || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
            return false;
        }
        if ($previous !== null && $previous[0] === $path && $time - $previous[3] <= self::DOUBLE_CLICK_SECONDS
            && hypot($x - $previous[1], $y - $previous[2]) <= self::DOUBLE_CLICK_RADIUS) {
            return true;
        }
        $this->lastPhpClick = [$path, $x, $y, $time];
        return false;
    }

    public function cancelClick(): void
    {
        $this->lastPhpClick = null;
    }

    /** @param list<string> $paths */
    public function copyDroppedFiles(array $paths, float $x, float $y): string
    {
        if ($this->root === null || $this->directory === null) {
            return 'Open or create a project to copy files.';
        }
        $entry = $this->entryAt($x, $y);
        $destination = ($entry['folder'] ?? false) ? $entry['path'] : $this->directory;
        $copied = 0;
        $error = null;
        foreach ($paths as $path) {
            try {
                ProjectFileImporter::copy($path, $destination, $this->root);
                ++$copied;
            } catch (RuntimeException $exception) {
                $error ??= $exception->getMessage();
            }
        }
        $this->refresh();
        if ($copied === 0) {
            return $error ?? 'Drop a file or folder to copy it.';
        }
        $notice = $copied === 1 ? 'Copied one item to the project.' : "Copied $copied items to the project.";
        return $error === null ? $notice : $notice . ' ' . $error;
    }

    private function browse(?string $directory): void
    {
        $this->directory = $directory;
        $this->scroll = 0;
        $this->selected = null;
        $this->refresh();
    }

    private function refresh(): void
    {
        $this->cancelClick();
        $this->entries = [];
        $this->readable = true;
        if ($this->directory === null) {
            return;
        }
        clearstatcache(true);
        $current = realpath($this->directory);
        if ($current === false || !is_dir($current) || !ProjectFileImporter::contains($this->root, $current)) {
            $this->directory = $this->root;
        }
        $listing = @scandir($this->directory, SCANDIR_SORT_NONE);
        $this->readable = $listing !== false;
        foreach ($listing ?: [] as $name) {
            if (str_starts_with($name, '.')) {
                continue;
            }
            $path = $this->directory . DIRECTORY_SEPARATOR . $name;
            if (is_link($path)) {
                $target = realpath($path);
                if ($target === false || !ProjectFileImporter::contains($this->root, $target)) {
                    continue;
                }
            }
            $folder = is_dir($path);
            if ($folder || is_file($path)) {
                $this->entries[] = ['name' => $name, 'path' => $path, 'folder' => $folder];
            }
        }
        usort($this->entries, static fn (array $a, array $b): int => ($b['folder'] <=> $a['folder'])
            ?: strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));
        $this->clampScroll();
    }

    /** @return array{name: string, path: string, folder: bool}|null */
    private function entryAt(float $x, float $y): ?array
    {
        $top = $this->top + self::LIST_OFFSET;
        if (!$this->capturesPointer($x, $y) || $y < $top) {
            return null;
        }
        return $this->entries[(int) floor(($y - $top + $this->scroll) / self::ROW)] ?? null;
    }

    private function clampScroll(): void
    {
        $this->scroll = max(0, min($this->scroll, count($this->entries) * self::ROW - max(0, $this->height - self::LIST_OFFSET)));
    }

    public function draw(VGContext $context, float $cursorX, float $cursorY): void
    {
        if ($this->height <= 0) {
            return;
        }
        $context->save();
        $context->scissor(0, $this->top, $this->width, $this->height);
        AnimationUi::rect($context, 0, $this->top, $this->width, $this->height, [26, 29, 36, 255]);
        AnimationUi::rect($context, 0, $this->top, $this->width, 1, AnimationUi::LINE);
        AnimationUi::rect($context, $this->width - 1, $this->top, 1, $this->height, AnimationUi::LINE);
        AnimationUi::text($context, 'FileSystem', 12, $this->top + 13, max(0, $this->width - 94), AnimationUi::ACCENT);
        if ($this->directory === null) {
            AnimationUi::text($context, 'Open a project', 12, $this->top + 42, $this->width - 24, AnimationUi::MUTED);
            $context->restore();
            return;
        }
        AnimationUi::button($context, $this->refreshButton(), 'Refresh');
        AnimationUi::button($context, $this->upButton(), 'Up', enabled: $this->directory !== $this->root);
        $relative = $this->directory === $this->root ? basename($this->root) : AssetPath::forProject($this->directory, $this->root);
        AnimationUi::text($context, $relative, 57, $this->top + 43, $this->width - 65, AnimationUi::MUTED);

        $listTop = $this->top + self::LIST_OFFSET;
        $listHeight = max(0, $this->height - self::LIST_OFFSET);
        $context->intersectScissor(0, $listTop, $this->width - 1, $listHeight);
        if ($this->entries === []) {
            AnimationUi::text($context, $this->readable ? 'Drop files here' : 'Folder unavailable', 12, $listTop + 8,
                $this->width - 24, AnimationUi::MUTED);
        }
        $first = intdiv($this->scroll, self::ROW);
        $y = $listTop - $this->scroll % self::ROW;
        for ($index = $first; $y < $listTop + $listHeight && isset($this->entries[$index]); ++$index, $y += self::ROW) {
            $entry = $this->entries[$index];
            $bounds = [6, $y + 1, $this->width - 12, self::ROW - 2];
            if ($entry['path'] === $this->selected || AnimationUi::hit($bounds, $cursorX, $cursorY)) {
                AnimationUi::rect($context, 6, $y + 1, $this->width - 12, self::ROW - 2, [43, 62, 88, 255], 4);
            }
            $color = $entry['folder'] ? AnimationUi::ACCENT : AnimationUi::MUTED;
            AnimationUi::rect($context, 13, $y + 7, 10, 10, $color, 2);
            if ($entry['folder']) {
                AnimationUi::rect($context, 13, $y + 5, 6, 4, $color, 1);
            }
            AnimationUi::text($context, $entry['name'], 30, $y + 7, $this->width - 44);
        }
        $content = count($this->entries) * self::ROW;
        if ($content > $listHeight && $listHeight > 0) {
            $thumb = min($listHeight, max(14, intdiv($listHeight * $listHeight, $content)));
            $offset = ($listHeight - $thumb) * $this->scroll / ($content - $listHeight);
            AnimationUi::rect($context, $this->width - 4, $listTop + $offset, 3, $thumb, AnimationUi::LINE, 1);
        }
        $context->restore();
    }

    /** @return array{int, int, int, int} */
    private function upButton(): array
    {
        return [8, $this->top + 35, 42, 23];
    }

    /** @return array{int, int, int, int} */
    private function refreshButton(): array
    {
        return [$this->width - 80, $this->top + 5, 72, 24];
    }
}
