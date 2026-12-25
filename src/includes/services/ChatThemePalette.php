<?php
/**
 * <module_context>
 * <name>ChatThemePalette</name>
 * <description>Fixed palette data and contrast checks for WEB_CHAT_THEMES.md.</description>
 * <dependencies>None.</dependencies>
 * <constraints>Names and seven palette keys match the approved chat theme spec.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

/** @phpstan-type ChatThemeProfile array{id:string,name:string,bg:string,text:string,mine:string,accent:string,panel:string,border:string,error:string} */
final class ChatThemePalette
{
    /** @var list<string> */
    public const COLOUR_KEYS = ['bg', 'text', 'mine', 'accent', 'panel', 'border', 'error'];

    /** @return list<array{id:string,name:string,bg:string,text:string,mine:string,accent:string,panel:string,border:string,error:string}> */
    public static function ready(): array
    {
        return [
            ['id'=>'daylight','name'=>'Daylight','bg'=>'#ffffff','text'=>'#1a2230','mine'=>'#dcebff','accent'=>'#1557c0','panel'=>'#eef2f7','border'=>'#c5cfdb','error'=>'#b3201f'],
            ['id'=>'paper','name'=>'Paper','bg'=>'#faf4e6','text'=>'#33291c','mine'=>'#eadfc4','accent'=>'#8a4a12','panel'=>'#f0e7d2','border'=>'#d3c5a6','error'=>'#a3231b'],
            ['id'=>'sol-light','name'=>'Solarized light','bg'=>'#fdf6e3','text'=>'#3f525a','mine'=>'#dfe8dd','accent'=>'#17689f','panel'=>'#eee8d5','border'=>'#cfc8b0','error'=>'#b3221f'],
            ['id'=>'graphite','name'=>'Graphite','bg'=>'#1f2023','text'=>'#ececee','mine'=>'#3a3d44','accent'=>'#f0a35a','panel'=>'#2b2d31','border'=>'#4a4d54','error'=>'#ff8a80'],
            ['id'=>'midnight','name'=>'Midnight','bg'=>'#0f1729','text'=>'#e3e9f6','mine'=>'#23396a','accent'=>'#8ab4ff','panel'=>'#1a2540','border'=>'#364569','error'=>'#ff8f8f'],
            ['id'=>'forest','name'=>'Forest','bg'=>'#12211a','text'=>'#e2efe6','mine'=>'#25503a','accent'=>'#7fd6a0','panel'=>'#1c3127','border'=>'#3a5a49','error'=>'#ff9488'],
            ['id'=>'sol-dark','name'=>'Solarized dark','bg'=>'#002b36','text'=>'#d3dcdc','mine'=>'#0d4a5a','accent'=>'#6cbcec','panel'=>'#073642','border'=>'#2c5a66','error'=>'#ff8f85'],
            ['id'=>'contrast','name'=>'High contrast','bg'=>'#000000','text'=>'#ffffff','mine'=>'#1d3f73','accent'=>'#ffd400','panel'=>'#1c1c1c','border'=>'#ffffff','error'=>'#ff9a9a'],
        ];
    }

    /** @param array<string,mixed> $profile @return list<string> */
    public static function contrastWarnings(array $profile): array
    {
        $bg = self::rgb((string)($profile['bg'] ?? '#000000'));
        $text = self::rgb((string)($profile['text'] ?? '#ffffff'));
        $mine = self::rgb((string)($profile['mine'] ?? '#000000'));
        $panel = self::rgb((string)($profile['panel'] ?? '#000000'));
        $accent = self::rgb((string)($profile['accent'] ?? '#000000'));
        $error = self::rgb((string)($profile['error'] ?? '#000000'));
        /** @var array{0:int,1:int,2:int} $dim */
        $dim = array_map(static fn(int $channel, int $base): int => (int)round($channel * .8 + $base * .2), $text, $bg);
        /** @var array<string,array{array{0:int,1:int,2:int},array{0:int,1:int,2:int}}> $pairs */
        $pairs = [
            'Text on the page' => [$text, $bg], 'Text in your messages' => [$text, $mine],
            'Text on cards' => [$text, $panel], 'Grey text on the page' => [$dim, $bg],
            'Highlight on the page' => [$accent, $bg], 'Highlight on cards' => [$accent, $panel],
            'Errors on the page' => [$error, $bg], 'Errors on cards' => [$error, $panel],
        ];
        $bad = [];
        foreach ($pairs as $label => [$foreground, $background]) if (self::contrast($foreground, $background) < 4.5) $bad[] = $label;
        return $bad;
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    /** @param array{0:int,1:int,2:int} $a @param array{0:int,1:int,2:int} $b */
    private static function contrast(array $a, array $b): float
    {
        $lum = static function (array $rgb): float {
            $values = array_map(static function (int $channel): float {
                $value = $channel / 255;
                return $value <= .04045 ? $value / 12.92 : (($value + .055) / 1.055) ** 2.4;
            }, $rgb);
            return .2126 * $values[0] + .7152 * $values[1] + .0722 * $values[2];
        };
        $first = $lum($a); $second = $lum($b);
        return (max($first, $second) + .05) / (min($first, $second) + .05);
    }
}
