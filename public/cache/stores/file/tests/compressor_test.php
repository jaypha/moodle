<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace cachestore_file;

use core_cache\definition;
use core_cache\store;

defined('MOODLE_INTERNAL') || die();

// Include the necessary evils.
global $CFG;
require_once($CFG->dirroot . '/cache/tests/fixtures/stores.php');
require_once($CFG->dirroot . '/cache/stores/file/lib.php');

/**
 * File cache test - compressor settings.
 *
 * @package   cachestore_file
 * @author    Jason den Dulk <jasondendulk@catalyst-au.net>
 * @copyright 2026 Catalyst IT Australia {@link http://www.catalyst-au.net}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\cachestore_file::class)]
final class compressor_test extends \cachestore_tests {
    /**
     * Returns the file store class name.
     *
     * @return string
     */
    protected function get_class_name() {
        return 'cachestore_file';
    }

    /**
     * Creates a file store, initialised with an ad hoc definition.
     *
     * @param int $compressor
     * @param array $extraconfig Additional store configuration, e.g. singledirectory or prescan.
     * @return \cachestore_file
     */
    public function create_store(int $compressor, array $extraconfig = []): \cachestore_file {
        $definition = definition::load_adhoc(store::MODE_APPLICATION, 'cachestore_file', 'phpunit_test');
        $config = array_merge(\cachestore_file::unit_test_configuration(), $extraconfig);
        $config['compressor'] = $compressor;
        $store = new \cachestore_file('Test', $config);
        $store->initialise($definition);

        return $store;
    }

    /**
     * Runs the standard store tests with each compressor.
     *
     * @return void
     */
    public function test_compressor(): void {
        $store = $this->create_store(\cachestore_file::COMPRESSOR_NONE);
        $this->run_tests($store);
        $store->purge();

        $store = $this->create_store(\cachestore_file::COMPRESSOR_PHP_GZIP);
        $this->run_tests($store);
        $store->purge();

        if (extension_loaded('zstd')) {
            $store = $this->create_store(\cachestore_file::COMPRESSOR_PHP_ZSTD);
            $this->run_tests($store);
            $store->purge();
        }
    }

    /**
     * Stored size estimates should reflect the compressed size of the data.
     *
     * @return void
     */
    public function test_estimate_stored_size(): void {
        $value = str_repeat('Compressible data. ', 1000);

        $store = $this->create_store(\cachestore_file::COMPRESSOR_NONE);
        $uncompressed = $store->estimate_stored_size('key', $value);
        $this->assertSame(strlen(serialize('key')) + strlen(serialize($value)), $uncompressed);

        $store = $this->create_store(\cachestore_file::COMPRESSOR_PHP_GZIP);
        $this->assertSame(
            strlen(serialize('key')) + strlen(gzencode(serialize($value))),
            $store->estimate_stored_size('key', $value)
        );
        $this->assertLessThan($uncompressed, $store->estimate_stored_size('key', $value));
    }

    /**
     * Finds the cache files of the test store that have the given extension.
     *
     * @param string $extension
     * @return string[]
     */
    protected function find_cache_files(string $extension): array {
        global $CFG;
        $files = [];
        $dir = $CFG->cachedir . '/cachestore_file/Test';
        if (!is_dir($dir)) {
            return $files;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (str_ends_with($file->getFilename(), $extension)) {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    /**
     * Cache files should use an extension matching the compressor, and purging should remove files written
     * under any compressor, so that changing the compressor setting does not leave files behind.
     *
     * @return void
     */
    public function test_purge_removes_files_from_other_compressors(): void {
        $gzipstore = $this->create_store(\cachestore_file::COMPRESSOR_PHP_GZIP);
        $this->assertTrue($gzipstore->set('key', 'value'));
        $this->assertCount(1, $this->find_cache_files('.cache.gz'));
        $this->assertCount(0, $this->find_cache_files('.cache'));

        // Same store, as if the admin had changed the compressor setting.
        $plainstore = $this->create_store(\cachestore_file::COMPRESSOR_NONE);
        $this->assertFalse($plainstore->get('key'));
        $this->assertTrue($plainstore->set('key', 'value'));
        $this->assertCount(1, $this->find_cache_files('.cache'));

        $plainstore->purge();
        $this->assertCount(0, $this->find_cache_files('.cache'));
        $this->assertCount(0, $this->find_cache_files('.cache.gz'));
    }

    /**
     * A store with an unknown or unavailable compressor should not be ready.
     *
     * @return void
     */
    public function test_unavailable_compressor_is_not_ready(): void {
        $config = \cachestore_file::unit_test_configuration();
        $config['compressor'] = 99;
        $store = new \cachestore_file('Test', $config);
        $this->assertDebuggingCalled();
        $this->assertFalse($store->is_ready());

        $config['compressor'] = \cachestore_file::COMPRESSOR_PHP_GZIP;
        $store = new \cachestore_file('Test', $config);
        $this->assertTrue($store->is_ready());
    }

    /**
     * Corrupt compressed data should be reported without dumping binary data, and return false.
     *
     * @return void
     */
    public function test_corrupt_compressed_file(): void {
        $store = $this->create_store(\cachestore_file::COMPRESSOR_PHP_GZIP);
        $this->assertTrue($store->set('key', 'value'));
        $files = $this->find_cache_files('.cache.gz');
        $this->assertCount(1, $files);
        file_put_contents($files[0], 'not gzip data');

        $this->assertFalse($store->get('key'));
        $this->assertDebuggingCalled();
        $store->purge();
    }

    /**
     * Data provider for {@see test_file_extension()}.
     *
     * @return array
     */
    public static function file_extension_provider(): array {
        $compressors = [
            'none' => [\cachestore_file::COMPRESSOR_NONE, '.cache'],
            'gzip' => [\cachestore_file::COMPRESSOR_PHP_GZIP, '.cache.gz'],
            'zstd' => [\cachestore_file::COMPRESSOR_PHP_ZSTD, '.cache.zst'],
        ];
        $layouts = [
            'subdirectories' => [false, false],
            'single directory' => [true, false],
            'subdirectories, prescan' => [false, true],
            'single directory, prescan' => [true, true],
        ];
        $cases = [];
        foreach ($compressors as $cname => [$compressor, $extension]) {
            foreach ($layouts as $lname => [$singledirectory, $prescan]) {
                $cases["{$cname}, {$lname}"] = [$compressor, $extension, $singledirectory, $prescan];
            }
        }
        return $cases;
    }

    /**
     * Cache files should be named with the extension matching the compressor, and contain data in that format.
     *
     * All key operations (has, get, delete, find_all, find_by_prefix) must work with the extension.
     *
     * @param int $compressor
     * @param string $extension Expected file extension.
     * @param bool $singledirectory
     * @param bool $prescan
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('file_extension_provider')]
    public function test_file_extension(int $compressor, string $extension, bool $singledirectory, bool $prescan): void {
        if ($compressor === \cachestore_file::COMPRESSOR_PHP_ZSTD && !extension_loaded('zstd')) {
            $this->markTestSkipped('The zstd extension is not loaded.');
        }
        $extraconfig = ['singledirectory' => $singledirectory, 'prescan' => $prescan];
        $store = $this->create_store($compressor, $extraconfig);
        $store->purge();

        $this->assertTrue($store->set('key1', 'value1'));
        $this->assertTrue($store->set('prefix_key2', 'value2'));

        // Files are named key + extension, and no files exist with any other extension.
        $files = $this->find_cache_files($extension);
        $names = array_map('basename', $files);
        sort($names);
        $this->assertSame(['key1' . $extension, 'prefix_key2' . $extension], $names);
        foreach (['.cache', '.cache.gz', '.cache.zst'] as $other) {
            if ($other !== $extension) {
                $this->assertCount(0, $this->find_cache_files($other), "Unexpected {$other} file");
            }
        }

        // The content is in the format the extension claims.
        $content = file_get_contents($files[array_search('key1' . $extension, array_map('basename', $files))]);
        switch ($compressor) {
            case \cachestore_file::COMPRESSOR_NONE:
                $this->assertSame(serialize('value1'), $content);
                break;
            case \cachestore_file::COMPRESSOR_PHP_GZIP:
                $this->assertStringStartsWith("\x1f\x8b", $content);
                $this->assertSame(serialize('value1'), gzdecode($content));
                break;
            case \cachestore_file::COMPRESSOR_PHP_ZSTD:
                $this->assertStringStartsWith("\x28\xb5\x2f\xfd", $content);
                $this->assertSame(serialize('value1'), zstd_uncompress($content));
                break;
        }

        // A new instance (which prescans, if enabled) finds the keys via their extension.
        $store = $this->create_store($compressor, $extraconfig);
        $this->assertTrue($store->has('key1'));
        $this->assertSame('value1', $store->get('key1'));
        $this->assertSame('value2', $store->get('prefix_key2'));

        // Keys are reported without the extension.
        $keys = $store->find_all();
        sort($keys);
        $this->assertSame(['key1', 'prefix_key2'], $keys);
        $this->assertSame(['prefix_key2'], $store->find_by_prefix('prefix_'));

        // Deleting removes the file with the extension.
        $this->assertTrue($store->delete('key1'));
        $this->assertFalse($store->has('key1'));
        $this->assertCount(1, $this->find_cache_files($extension));

        $store->purge();
        $this->assertCount(0, $this->find_cache_files($extension));
    }

    /**
     * A store must not see files written under a different compressor, as it cannot read them.
     *
     * @return void
     */
    public function test_files_with_other_extensions_are_ignored(): void {
        $gzipstore = $this->create_store(\cachestore_file::COMPRESSOR_PHP_GZIP);
        $gzipstore->purge();
        $this->assertTrue($gzipstore->set('key', 'value'));

        foreach ([false, true] as $prescan) {
            $plainstore = $this->create_store(\cachestore_file::COMPRESSOR_NONE, ['prescan' => $prescan]);
            $this->assertFalse($plainstore->has('key'));
            $this->assertFalse($plainstore->get('key'));
            $this->assertSame([], $plainstore->find_all());
            $this->assertSame([], $plainstore->find_by_prefix('k'));
            $this->assertSame(0, $plainstore->cache_size_details()->items);

            // Deleting through the wrong store leaves the other file alone.
            $this->assertFalse($plainstore->delete('key'));
            $this->assertCount(1, $this->find_cache_files('.cache.gz'));
        }

        // The gzip store still reads its own data.
        $this->assertSame('value', $gzipstore->get('key'));
        $gzipstore->purge();
    }
}
