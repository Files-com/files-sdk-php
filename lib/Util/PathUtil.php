<?php

namespace Files\Util;

use Error;

/**
 * Class PathUtil
 *
 * @package Files
 */
class PathUtil
{
    private static $nullByte = '/\x00{1,}/';
    private static $leadingAndTrailingSlashes = '/(\/)*$|^(\/)*/';
    private static $twoOrMoreSlashes = '/(\/){2,}/';
    private static $comparisonMap;
    // A local path's final component: what follows its last slash or backslash, or a drive letter's colon.
    private static $finalComponent = '#^(?:[A-Za-z]:)?(?:.*[/\\\\])?#s';
    // A name Windows reserves for a device, in any case, with any spaces after it, then anything after a dot or a colon,
    // such as the extension in NUL.txt. The same pattern is in every Files.com SDK, with the superscripts 1, 2 and 3
    // written as their UTF-8 bytes.
    private static $windowsDevice = '/^(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|(?:COM|LPT)(?:[0-9]|\xC2[\xB9\xB2\xB3])) *(?:[.:].*)?$/isD';

    /**
     * @param string[] $args
     * @return string
     */
    public static function normalizeForComparison(...$args)
    {
        if (self::$comparisonMap === null) {
            $data = json_decode(file_get_contents(__DIR__ . '/../../shared/path_comparison.json'), true);
            self::$comparisonMap = [];
            foreach ($data['mapping'] as $hex => $replacement) {
                $character = mb_convert_encoding(pack('N', hexdec(strval($hex))), 'UTF-8', 'UTF-32BE');
                self::$comparisonMap[$character] = $replacement;
            }
        }
        return preg_replace_callback('/[^ -@\[-~]/u', function ($match) {
            return isset(self::$comparisonMap[$match[0]]) ? self::$comparisonMap[$match[0]] : $match[0];
        }, self::normalize($args));
    }

    /**
     * @param string $a
     * @param string $b
     * @return boolean
     */
    public static function same($a, $b)
    {
        return self::normalizeForComparison($a) === self::normalizeForComparison($b);
    }

    public static function cleanpath($path)
    {
        $path = preg_replace(self::$nullByte, "", $path);
        $path = str_replace('\\', '/', $path);
        $path = preg_replace(self::$leadingAndTrailingSlashes, "", $path);
        $path = preg_replace(self::$twoOrMoreSlashes, addslashes("/"), $path);
        if ($path == "." || $path == "..") {
            return "";
        }
        return $path;
    }

    public static function normalize(...$args)
    {
        $allPaths = [];
        if (count($args) == 1 && is_array($args[0])) {
            $args = $args[0];
        }

        foreach ($args as $arg) {
            $paths = explode('/', str_replace('\\', '/', strval($arg)));
            foreach ($paths as $path) {
                $path = self::u8($path);
                $path = preg_replace(self::$nullByte, "", $path);
                $path = self::cleanpath($path);
                if ($path != null && strlen($path) > 0) {
                    $allPaths[] = $path;
                }
            }
        }

        return implode('/', $allPaths);
    }

    /**
     * Refuses $localPath as a download's destination on Windows when its final component is a device's name, such as
     * NUL or com1.txt, which Windows opens as that device. The download helpers call this before they send any request
     * or open any local file. Elsewhere every path is accepted.
     *
     * @param string $localPath The local destination path.
     * @param string $phpOs The operating system, as PHP_OS names it.
     * @return void
     * @throws \Files\Exception\InvalidParameterException When $localPath names a Windows device.
     */
    public static function refuseWindowsDeviceName($localPath, $phpOs = PHP_OS)
    {
        if (stripos((string) $phpOs, 'win') !== 0) {
            return;
        }

        $name = preg_replace(self::$finalComponent, '', (string) $localPath);
        if (preg_match(self::$windowsDevice, $name) === 1) {
            throw new \Files\Exception\InvalidParameterException('Bad parameter: "' . $localPath . '" is not a valid file name on this computer: Windows reserves "' . $name . '" for a device');
        }
    }

    private static function u8($str)
    {
        try {
            return mb_convert_encoding($str, 'UTF-8');
        } catch (Error $e) {
            // NOOP
        }
    }
}
