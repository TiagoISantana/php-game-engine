<?php

declare(strict_types=1);

namespace GameEngine\Rendering;

use GL\VectorGraphics\VGContext;

/** @internal Displays frame and CPU timing while the scene runs. */
final class FrameProfiler
{
    public bool $visible = false;
    /** @var list<float> */
    private array $frameTimes = [];
    /** @var list<string> */
    private array $lines = [];

    /** @param array{int, int} $drawStats Draw calls and submitted triangles. */
    public function record(float $frame, float $update, float $render, array $drawStats, int $nodes): void
    {
        $this->frameTimes[] = $frame;
        if (count($this->frameTimes) > 120) {
            array_shift($this->frameTimes);
        }
        $average = array_sum($this->frameTimes) / count($this->frameTimes);
        $this->lines = [
            'Profiler F3',
            sprintf('Frame %.2f ms  Avg %.2f', $frame, $average),
            sprintf('CPU Update %.2f ms', $update),
            sprintf('CPU Render %.2f ms', $render),
            sprintf('Draws %d  Triangles %d', ...$drawStats),
            sprintf('Nodes %d  PHP %.1f MB', $nodes, memory_get_usage() / (1024 * 1024)),
        ];
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        if (!$this->visible || $this->frameTimes === []) {
            return;
        }
        $panelWidth = min(248, $width);
        $left = max(0, $width - $panelWidth - 12);
        $top = 60;
        $context->save();
        $context->scissor($left, $top, $panelWidth, max(0, $height - $top));
        $context->beginPath();
        $context->roundedRect($left, $top, $panelWidth, 152, 4);
        $context->fillColori(18, 24, 35, 242);
        $context->fill();
        foreach ($this->lines as $row => $line) {
            Hud::drawBitmapText($context, $line, $left + 8, $top + 8 + 16 * $row, 2);
        }
        $peak = max(33.333, max($this->frameTimes));
        $barWidth = ($panelWidth - 16) / 120.0;
        $context->beginPath();
        foreach ($this->frameTimes as $index => $time) {
            $barHeight = max(1.0, 35.0 * $time / $peak);
            $context->rect($left + 8 + $index * $barWidth, $top + 145 - $barHeight, max(0.5, $barWidth - 0.5), $barHeight);
        }
        $context->fillColori(100, 172, 242, 255);
        $context->fill();
        $context->restore();
    }
}
