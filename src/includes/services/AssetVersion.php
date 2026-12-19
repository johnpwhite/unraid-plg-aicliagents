<?php
/**
 * <module_context>
 *     <name>AssetVersion</name>
 *     <description>The cache tag (?v=) of the page's own script and style files. The tag changes when a file changes.</description>
 *     <dependencies>None.</dependencies>
 *     <constraints>Static methods only. Reads files; writes nothing.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AssetVersion {

    /**
     * The newest file time when it is above 0. A read-only generation gives every file time 0:
     * then the tag is a short hash of the file contents, so new content gives a new tag.
     * The fallback is used only when no file can be read.
     *
     * @param list<string> $files
     */
    public static function tag(array $files, string $fallback): string {
        $files = array_values(array_unique($files));
        sort($files);
        $max = 0;
        foreach ($files as $f) {
            $max = max($max, (int)(@filemtime($f) ?: 0));
        }
        if ($max > 0) {
            return (string)$max;
        }
        $parts = [];
        foreach ($files as $f) {
            $h = @md5_file($f);
            if ($h !== false) {
                $parts[] = $h;
            }
        }
        return $parts === [] ? $fallback : substr(md5(implode('', $parts)), 0, 12);
    }
}
