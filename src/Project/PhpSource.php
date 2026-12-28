<?php

declare(strict_types=1);

namespace GameEngine\Project;

use ParseError;
use RuntimeException;

/** PHP source authored in the editor and stored with a scene. */
final class PhpSource
{
    public const NODE_TEMPLATE = <<<'PHP'
        <?php

        use GameEngine\Input;
        use GameEngine\Project\ProjectRuntime;
        use GameEngine\Scene\Entity;

        return static function (Entity $node, ProjectRuntime $game, Input $input, float $deltaTime): void {

        };

        PHP;

    public static function check(string $source): void
    {
        if (preg_match('/\A<\?php(?:\s|$)/i', $source) !== 1) {
            throw new RuntimeException('Start the script with <?php on line 1.');
        }
        try {
            token_get_all($source, TOKEN_PARSE);
        } catch (ParseError $error) {
            throw new RuntimeException('PHP line ' . $error->getLine() . ' - ' . $error->getMessage(), previous: $error);
        }
    }

    /** @internal Compacts PHP written to an exported build. */
    public static function minify(string $source): string
    {
        $result = '';
        $separator = '';
        foreach (token_get_all($source) as $token) {
            if (is_string($token)) {
                $result .= $separator . $token;
                $separator = '';
                continue;
            }

            [$kind, $text] = $token;
            if ($kind === T_LINE || $kind === T_HALT_COMPILER) {
                // Keep line-sensitive code and files with an appended payload byte-for-byte.
                return $source;
            }
            if ($kind === T_WHITESPACE || ($kind === T_COMMENT
                && !str_starts_with($text, '/*!')
                && preg_match('/\b(?:copyright|license|SPDX-License-Identifier)\b/i', $text) !== 1)) {
                if ($separator === '') {
                    $separator = ' ';
                }
                continue;
            }

            $result .= $separator . $text;
            $separator = $kind === T_COMMENT && (str_starts_with($text, '//') || str_starts_with($text, '#'))
                ? "\n" : '';
        }

        return strlen($result) < strlen($source) ? $result : $source;
    }

    /** @internal Called only by the game runtime. */
    public static function run(string $source): mixed
    {
        self::check($source);
        return eval('?>' . $source);
    }
}
