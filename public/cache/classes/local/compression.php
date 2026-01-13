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

namespace core_cache\local;

/**
 * A trait to handle compression and decompression of values.
 *
 * @package    core_cache
 * @copyright  2026 Catalyst IT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait compression {
    /** @var int Compressor: none. */
    public const int COMPRESSOR_NONE = 0;

    /** @var int Compressor: PHP gzip. */
    public const int COMPRESSOR_PHP_GZIP = 1;

    /** @var int Compressor: PHP Zstandard. This requires the Zstandard extension to be installed. */
    public const int COMPRESSOR_PHP_ZSTD = 2;

    /**
     * Compressor to use.
     *
     * @var int
     */
    protected $compressor = self::COMPRESSOR_NONE;

    /**
     * Gets the compressors that can be selected, for use in the store configuration form.
     *
     * Zstandard is only included if the zstd PHP extension is loaded.
     *
     * @return array Compressor names, keyed by compressor constant.
     */
    public static function config_get_compressor_options(): array {
        $arr = [
            self::COMPRESSOR_NONE     => get_string('compressor_none', 'core_cache'),
            self::COMPRESSOR_PHP_GZIP => get_string('compressor_php_gzip', 'core_cache'),
        ];

        // Check if the Zstandard PHP extension is installed.
        if (extension_loaded('zstd')) {
            $arr[self::COMPRESSOR_PHP_ZSTD] = get_string('compressor_php_zstd', 'core_cache');
        }

        return $arr;
    }

    /**
     * Adds edit form elements for compression.
     *
     * @param \MoodleQuickForm $mform
     * @param string $helpcomponent Component containing the 'usecompressor' help string, for store-specific help.
     * @return \html_quickform_element|object
     */
    public static function add_compression_edit_form_elements(
        \MoodleQuickForm $mform,
        string $helpcomponent = 'core_cache',
    ) {
        $compressoroptions = self::config_get_compressor_options();
        $element = $mform->addElement('select', 'compressor', get_string('usecompressor', 'core_cache'), $compressoroptions);
        $mform->addHelpButton('compressor', 'usecompressor', $helpcomponent);
        $mform->setDefault('compressor', self::COMPRESSOR_NONE);
        $mform->setType('compressor', PARAM_INT);
        return $element;
    }

    /**
     * Checks whether the configured compressor is known and its PHP functions are available.
     *
     * For example, a store may have been configured to use Zstandard and the extension later removed.
     *
     * @return bool
     */
    public function is_compressor_available(): bool {
        return match ($this->compressor) {
            self::COMPRESSOR_NONE => true,
            self::COMPRESSOR_PHP_GZIP => function_exists('gzencode'),
            self::COMPRESSOR_PHP_ZSTD => function_exists('zstd_compress'),
            default => false,
        };
    }

    /**
     * Compresses the given value with the configured compressor.
     *
     * @param string $value
     * @return string|false The compressed value, or false on failure.
     */
    protected function compress(string $value) {
        switch ($this->compressor) {
            case self::COMPRESSOR_NONE:
                return $value;

            case self::COMPRESSOR_PHP_GZIP:
                return gzencode($value);

            case self::COMPRESSOR_PHP_ZSTD:
                return zstd_compress($value);

            default:
                debugging("Invalid compressor: {$this->compressor}");
                return $value;
        }
    }

    /**
     * Uncompresses the given value with the configured compressor.
     *
     * @param string|false $value
     * @return string|false The uncompressed value, or false if the value is false or cannot be uncompressed.
     */
    protected function uncompress($value) {
        if ($value === false) {
            return false;
        }

        switch ($this->compressor) {
            case self::COMPRESSOR_NONE:
                break;
            case self::COMPRESSOR_PHP_GZIP:
                $value = gzdecode($value);
                break;
            case self::COMPRESSOR_PHP_ZSTD:
                $value = zstd_uncompress($value);
                break;
            default:
                debugging("Invalid compressor: {$this->compressor}");
        }

        return $value;
    }
}
