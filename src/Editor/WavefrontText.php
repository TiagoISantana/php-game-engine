<?php

declare(strict_types=1);

namespace GameEngine\Editor;

use RuntimeException;

/** @internal Reads logical records from local OBJ and MTL files. */
final class WavefrontText
{
    private const MAX_RECORD_BYTES = 262_144;

    /** @return iterable<array{string, string, int}> Directive, argument text, and line number. */
    public static function records(string $path, string $kind): iterable
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            throw new RuntimeException('Could not open ' . $kind . ' file ' . basename($path));
        }
        $lineNumber = 0;
        $record = '';
        try {
            while (($line = fgets($file, self::MAX_RECORD_BYTES + 1)) !== false) {
                ++$lineNumber;
                if ($lineNumber === 1 && str_starts_with($line, "\xEF\xBB\xBF")) {
                    $line = substr($line, 3);
                }
                if (strlen($line) >= self::MAX_RECORD_BYTES) {
                    throw new RuntimeException("$kind line $lineNumber is too long");
                }
                $content = preg_replace('/(?:"[^"]*"|\x27[^\x27]*\x27)(*SKIP)(*F)|#.*/', '', $line);
                $record .= rtrim($content ?? throw new RuntimeException("Invalid $kind line $lineNumber"));
                if (strlen($record) >= self::MAX_RECORD_BYTES) {
                    throw new RuntimeException("$kind line $lineNumber is too long");
                }
                if (str_ends_with($record, '\\')) {
                    $record = substr($record, 0, -1) . ' ';
                    continue;
                }
                [$directive, $value] = array_pad(preg_split('/\s+/', ltrim($record), 2), 2, '');
                $record = '';
                if ($directive !== '') {
                    yield [$directive, $value, $lineNumber];
                }
            }
            if (!feof($file) || $record !== '') {
                throw new RuntimeException("Incomplete $kind at line $lineNumber");
            }
        } finally {
            fclose($file);
        }
    }

    public static function unquote(string $value): string
    {
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            return substr($value, 1, -1);
        }
        return $value;
    }
}
