<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use Closure;
use GameEngine\Input;
use GameEngine\Project\AssetPath;
use GameEngine\Project\ExportOptions;
use GameEngine\Project\ExportPlatform;
use GameEngine\Project\MacAppIcon;
use GameEngine\Project\PortableAppIcon;
use GameEngine\Project\PortablePhpRuntime;
use GameEngine\Project\Project;
use GameEngine\Project\ProjectBuild;
use GameEngine\Rendering\RenderingBackend;
use GL\VectorGraphics\VGContext;
use RuntimeException;

/** @internal Configures the selected platform's build. */
final class ExportDialog
{
    private TextDialog|AnimationChoice|MessageDialog|null $dialog = null;
    private ExportPlatform $platform;
    private ?string $destinationFolder = null;
    private bool $exported = false;

    /**
     * @param array<string, ExportOptions> $options
     * @param Closure(string, ExportPlatform, array): void $export
     * @param (Closure(ExportPlatform, array<string, ExportOptions>): void)|null $rememberSettings
     */
    public function __construct(
        private readonly Project $project,
        private array $options,
        private readonly Closure $export,
        ?ExportPlatform $platform = null,
        private readonly ?Closure $rememberSettings = null,
    ) {
        $this->platform = $platform ?? ExportPlatform::host();
    }

    public function update(Input $input, int $width, int $height): bool
    {
        if ($this->dialog !== null) {
            if ($this->dialog->update($input, $width, $height)) {
                $this->dialog = null;
            }
            return $this->exported;
        }
        if (!$input->isFocused()) {
            return false;
        }
        if ($input->wasPressed(GLFW_KEY_ESCAPE)) {
            return true;
        }
        foreach ($input->mousePresses(GLFW_MOUSE_BUTTON_LEFT) as [$x, $y]) {
            foreach ($this->buttons($this->panel($width, $height)) as $action => [$bounds, , , $enabled]) {
                if (!$enabled || !AnimationUi::hit($bounds, $x, $y)) {
                    continue;
                }
                if ($action === 'cancel') {
                    return true;
                }
                try {
                    match ($action) {
                        'platform' => $this->choosePlatform(),
                        'name' => $this->editName(),
                        'icon' => $this->chooseIcon(),
                        'default' => $this->setIcon(null),
                        'runtime' => $this->chooseRuntime(),
                        'renderer' => $this->chooseRenderer(),
                        'export' => $this->chooseDestination(),
                    };
                } catch (RuntimeException $error) {
                    $this->dialog = new MessageDialog('Export Error', $error->getMessage());
                }
                return $this->exported;
            }
        }
        return false;
    }

    public function draw(VGContext $context, int $width, int $height): void
    {
        [$left, $top, $panelWidth] = $panel = $this->panel($width, $height);
        AnimationUi::rect($context, 0, 0, $width, $height, [3, 6, 11, 164]);
        AnimationUi::rect($context, $left, $top, $panelWidth, $panelHeight, AnimationUi::PANEL, 6);
        AnimationUi::text($context, 'Export Build', $left + 14, $top + 17, $panelWidth - 28);
        AnimationUi::text($context, 'App Name', $left + 14, $top + 76, $panelWidth - 28, AnimationUi::MUTED);
        AnimationUi::text($context, 'App Icon', $left + 14, $top + 130, $panelWidth - 28, AnimationUi::MUTED);
        $icon = $this->settings()->iconPath;
        AnimationUi::text($context, $icon === null ? 'Default icon' : basename($icon),
            $left + 14, $top + 149, $panelWidth - 28);
        if ($this->platform !== ExportPlatform::MacOS) {
            $runtime = $this->settings()->runtimePath;
            AnimationUi::text($context, $runtime ?? 'Select a portable PHP runtime with PHP-GLFW',
                $left + 14, $top + 231, $panelWidth - 28, AnimationUi::MUTED);
        }
        foreach ($this->buttons($panel) as [$bounds, $label, $active, $enabled]) {
            AnimationUi::button($context, $bounds, $label, $active, $enabled);
        }
        $this->dialog?->draw($context, $width, $height);
    }

    private function choosePlatform(): void
    {
        $labels = [];
        foreach (ExportPlatform::cases() as $platform) {
            $labels[$platform->value] = $platform->label();
        }
        $this->dialog = new AnimationChoice('Choose Export Platform', $labels, function (string $platform): void {
            $next = ExportPlatform::from($platform);
            if ($next !== $this->platform) {
                $this->rememberSettings?->__invoke($next, $this->options);
                $this->platform = $next;
            }
        }, current: $this->platform->value, confirm: true);
    }

    private function editName(): void
    {
        $this->dialog = new TextDialog('App Name', 'Leave blank to use the project name', 'Apply',
            function (string $name): void {
                $options = $this->settings();
                $this->setOptions(new ExportOptions($name, $options->iconPath, $options->runtimePath,
                    $this->platform, $options->renderingBackend));
            }, path: $this->appName(), placeholder: 'Use project name', errorTitle: 'Export Error');
    }

    private function chooseIcon(): void
    {
        $notice = '';
        $icon = $this->settings()->iconPath;
        $formats = match ($this->platform) {
            ExportPlatform::MacOS => 'ICNS, PNG, or JPEG',
            ExportPlatform::Windows => 'ICO, PNG, or JPEG',
            ExportPlatform::Linux => 'PNG or JPEG',
        };
        if (MacFilePicker::isAvailable()) {
            try {
                $directory = $icon === null ? $this->project->directory : dirname($icon);
                $path = MacFilePicker::choose('Choose a ' . $formats . ' app icon', $directory);
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
            if ($notice === '') {
                if ($path !== null) {
                    $this->assignIcon($path);
                }
                return;
            }
        }
        $this->dialog = new TextDialog('App Icon', 'Path to a ' . $formats . ' file', 'Choose',
            $this->assignIcon(...), path: $icon ?? '', notice: $notice, errorTitle: 'Export Error');
    }

    private function assignIcon(string $path): void
    {
        $absolute = AssetPath::absolute($path, $this->project->directory);
        if ($this->platform === ExportPlatform::MacOS) {
            MacAppIcon::check($absolute);
        } else {
            PortableAppIcon::check($absolute, $this->platform);
        }
        $this->setIcon($absolute);
    }

    private function setIcon(?string $icon): void
    {
        $options = $this->settings();
        $this->setOptions(new ExportOptions($options->name, $icon, $options->runtimePath,
            $this->platform, $options->renderingBackend));
    }

    private function chooseRenderer(): void
    {
        $options = $this->settings();
        $choices = [];
        foreach (RenderingBackend::cases() as $backend) {
            $choices[$backend->value] = $backend->label();
        }
        $this->dialog = new AnimationChoice('macOS Rendering Backend', $choices, function (string $value) use ($options): void {
            $this->setOptions(new ExportOptions($options->name, $options->iconPath, $options->runtimePath,
                $this->platform, RenderingBackend::from($value)));
        }, current: $options->renderingBackend->value, confirm: true);
    }

    private function chooseRuntime(): void
    {
        $options = $this->settings();
        $apply = function (string $folder) use ($options): void {
            $absolute = AssetPath::absolute($folder, $this->project->directory);
            $runtime = PortablePhpRuntime::directory($absolute, $this->platform);
            $this->setOptions(new ExportOptions($options->name, $options->iconPath, $runtime, $this->platform));
        };
        $notice = '';
        if (MacFilePicker::isAvailable()) {
            try {
                $folder = MacFilePicker::chooseFolder('Choose the ' . $this->platform->label() . ' PHP runtime folder',
                    $options->runtimePath ?? $this->project->directory);
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
            if ($notice === '') {
                if ($folder !== null) {
                    $apply($folder);
                }
                return;
            }
        }
        $this->dialog = new TextDialog('PHP Runtime', 'Folder containing PHP and PHP-GLFW', 'Choose',
            $apply, path: $options->runtimePath ?? '', notice: $notice, errorTitle: 'Export Error');
    }

    private function chooseDestination(): void
    {
        $parent = $this->destinationFolder ?? dirname($this->project->directory);
        $notice = '';
        if ($this->platform === ExportPlatform::MacOS && PHP_OS_FAMILY !== 'Darwin') {
            throw new RuntimeException('Build macOS apps on a Mac.');
        }
        if ($this->platform !== ExportPlatform::MacOS && $this->settings()->runtimePath === null) {
            throw new RuntimeException('Choose a ' . $this->platform->label() . ' PHP runtime.');
        }
        if (MacFilePicker::isAvailable()) {
            try {
                $folder = MacFilePicker::chooseFolder('Choose a folder to hold the ' . $this->platform->label() . ' build', $parent);
            } catch (RuntimeException $error) {
                $notice = $error->getMessage();
            }
            if ($notice === '') {
                if ($folder !== null) {
                    $this->exportToFolder($folder);
                }
                return;
            }
        }
        $this->dialog = new TextDialog('Export Build', 'Folder where the build will be created', 'Export',
            $this->exportToFolder(...), path: $parent, notice: $notice, errorTitle: 'Export Error');
    }

    private function exportToFolder(string $folder): void
    {
        if ($folder === '') {
            throw new RuntimeException('Choose a folder to hold the build.');
        }
        $folder = AssetPath::absolute($folder, getcwd() ?: dirname($this->project->directory));
        $folderPath = rtrim($folder, PHP_OS_FAMILY === 'Windows' ? '/\\' : '/');
        if (!is_dir($folder) && (file_exists($folderPath) || is_link($folderPath))) {
            throw new RuntimeException('Choose an output folder, such as Downloads.');
        }
        $this->destinationFolder = $folder;
        $mac = $this->platform === ExportPlatform::MacOS;
        $name = $mac ? $this->appName() : $this->appName() . ' ' . $this->platform->label();
        $this->exportTo(ProjectBuild::availablePath($folder, $name, $mac ? '.app' : ''));
    }

    private function exportTo(string $path): void
    {
        ($this->export)($path, $this->platform, $this->options);
        $this->exported = true;
    }

    private function appName(): string
    {
        return $this->settings()->name ?? $this->project->name();
    }

    private function settings(): ExportOptions
    {
        return $this->options[$this->platform->value] ?? new ExportOptions();
    }

    private function setOptions(ExportOptions $next): void
    {
        if ($next != $this->settings()) {
            $options = $this->options;
            $options[$this->platform->value] = $next;
            $this->rememberSettings?->__invoke($this->platform, $options);
            $this->options = $options;
        }
    }

    /** @return array{int, int, int, int} */
    private function panel(int $width, int $height): array
    {
        $w = min(520, max(1, $width - 24));
        $h = $this->platform === ExportPlatform::MacOS ? 291 : 314;
        return [intdiv($width - $w, 2), max(0, intdiv($height - $h, 2)), $w, $h];
    }

    private function buttons(array $panel): array
    {
        [$left, $top, $width, $height] = $panel;
        $buttons = [
            'platform' => [[$left + 14, $top + 37, $width - 28, 28], 'Platform  ' . $this->platform->label(), false, true],
            'name' => [[$left + 14, $top + 91, $width - 28, 29], $this->appName(), false, true],
            'icon' => [[$left + 14, $top + 164, 106, 26], 'Choose Icon', false, true],
            'default' => [[$left + 128, $top + 164, 108, 26], 'Use Default', false, $this->settings()->iconPath !== null],
            'cancel' => [[$left + 14, $top + $height - 44, 78, 30], 'Cancel', false, true],
            'export' => [[$left + $width - 102, $top + $height - 44, 88, 30], 'Export', true, true],
        ];
        if ($this->platform !== ExportPlatform::MacOS) {
            $buttons['runtime'] = [[$left + 14, $top + 197, 175, 26], 'Choose PHP Runtime', false, true];
        } else {
            $buttons['renderer'] = [[$left + 14, $top + 197, $width - 28, 26],
                'Rendering Backend  ' . $this->settings()->renderingBackend->label(), false, true];
        }
        return $buttons;
    }
}
