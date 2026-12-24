<?php

/**
 *      ****  *  *     *  ****  ****  *    *
 *      *  *  *  * *   *  *  *  *  *   *  *
 *      ****  *  *  *  *  *  *  *  *    *
 *      *     *  *   * *  *  *  *  *   *  *
 *      *     *  *    **  ****  ****  *    *
 * @author   Pinoox
 * @link https://www.pinoox.com/
 * @license  https://opensource.org/licenses/MIT MIT License
 */

namespace Pinoox\Component\Helpers;

use Illuminate\Database\Eloquent\Builder;
use Pinoox\Component\File;
use ReflectionClass;

class HelperAnnotations
{
    /** @var array<string, array{mtime: int, size: int, tags: array<string, string>}> */
    private static array $headerTagCache = [];

    /**
     * Get Tags Current Block in a file (fast header-only scan without token_get_all).
     *
     * @param string $file
     * @return array
     */
    public static function getTagsCurrentBlockInFile(string $file): array
    {
        if ($file === '' || !is_file($file)) {
            return [];
        }

        $mtime = (int) (@filemtime($file) ?: 0);
        $size = (int) (@filesize($file) ?: 0);
        $cached = self::$headerTagCache[$file] ?? null;
        if ($cached !== null && $cached['mtime'] === $mtime && $cached['size'] === $size) {
            return $cached['tags'];
        }

        $tags = [];
        $handle = @fopen($file, 'rb');
        if ($handle !== false) {
            $header = (string) fread($handle, 4096);
            fclose($handle);

            if (preg_match('#/\*\*(.*?)\*/#s', $header, $blockMatch) === 1) {
                $docBlock = $blockMatch[1];
                if (\preg_match_all('/@(?P<name>[A-Za-z_-]+)(?:[ \t]+(?P<value>.*?))?[ \t]*\r?$/m', $docBlock, $matches)) {
                    $numMatches = \count($matches[0]);
                    for ($i = 0; $i < $numMatches; ++$i) {
                        $tags[$matches['name'][$i]] = (string) $matches['value'][$i];
                    }
                }
            }
        }

        self::$headerTagCache[$file] = [
            'mtime' => $mtime,
            'size' => $size,
            'tags' => $tags,
        ];

        return $tags;
    }

    public static function clearHeaderTagCache(?string $file = null): void
    {
        if ($file === null) {
            self::$headerTagCache = [];

            return;
        }

        unset(self::$headerTagCache[$file]);
    }

    /**
     * @throws \ReflectionException
     */
    public static function getUsesInPHPFile(ReflectionClass|string $class): array
    {
        if (is_string($class)) {
            $class = new ReflectionClass($class);
        }
        $regex = '/^use\s+(?P<class>[\w\\\\]+)(?:\s+as\s+(?P<alias>\w+))?;/m';
        $source = file_get_contents($class->getFileName());
        preg_match_all($regex, $source, $matches, PREG_SET_ORDER, 0);
        $result = [];
        foreach ($matches as $match) {
            $usedClass = $match['class'];
            $className = $match['alias'] ?? basename(str_replace('\\', '/', $match['class']));
            $result[$className] = $usedClass;
        }

        return $result;
    }

    public static function getTagsIntoComment(string $text): array
    {
        $tags = [];

        $text = preg_replace('/\/\*\*|\*\/|\*\s?/m', '', $text);

        if (preg_match_all('/@(\w+)\s+(.*?)(?=\n|$)/s', $text, $matches)) {
            foreach ($matches[1] as $key => $tagName) {
                if (!isset($tags[$tagName])) {
                    $tags[$tagName] = [];
                }
                $tags[$tagName][] = trim($matches[2][$key]);
            }
        }

        return $tags;
    }

    /**
     * Get comments in a file
     *
     * @param string $file
     * @return array
     */
    public static function getDocBlocks(string $file): array
    {
        $comments = [];
        if (is_file($file)) {
            $tokens = token_get_all(file_get_contents($file));
            $comments = array();
            foreach ($tokens as $token) {
                if ($token[0] == T_DOC_COMMENT) {
                    $comments[] = $token[1];
                }
            }
        }
        return $comments;
    }

    /**
     * Generate DocBlock
     *
     * @param string $description
     * @param array $tags
     * @param string $preLine
     * @return string
     */
    public static function generateDocBlock(string $description, array $tags = [], string $preLine = ''): string
    {
        $result = $preLine . '/**' . "\n";
        $result .= $preLine . ' * ' . $description . "\n";

        foreach ($tags as $key => $value) {
            $result .= $preLine . ' * @' . $key . ' ' . $value . "\n";
        }

        $result .= $preLine . ' */';

        return $result;
    }
}