<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\tests\units;

use PHPUnit\Framework\TestCase;

use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\touch;
use function Safe\unlink;

/**
 * Calendar bundle tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CalendarBundle extends TestCase
{
    private const array FILES = [
        'webroot/js/calendar.bundle.js',
        'js/calendar.js',
        'package-lock.json',
        'webpack.config.js',
    ];

    private string $root;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/' . uniqid('galette-events-', more_entropy: true);
        mkdir($this->root . '/webroot/js', recursive: true);
        mkdir($this->root . '/js');
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        foreach (self::FILES as $file) {
            if (file_exists($this->root . '/' . $file)) {
                unlink($this->root . '/' . $file);
            }
        }
        foreach (['/webroot/js', '/webroot', '/js', ''] as $dir) {
            rmdir($this->root . $dir);
        }
    }

    /**
     * Bundle is outdated as soon as one of its sources is newer
     */
    public function testOutdated(): void
    {
        $bundle = new \GaletteEvents\CalendarBundle($this->root);
        $sources = array_slice(self::FILES, 1);
        foreach ($sources as $source) {
            touch($this->root . '/' . $source, 1000);
        }
        $this->assertFalse($bundle->isBuilt());
        $this->assertFalse($bundle->isOutdated());

        touch($this->root . '/' . self::FILES[0], 2000);
        $this->assertTrue($bundle->isBuilt());
        $this->assertFalse($bundle->isOutdated());

        foreach ($sources as $source) {
            touch($this->root . '/' . $source, 3000);
            clearstatcache();
            $this->assertTrue($bundle->isOutdated(), $source);
            touch($this->root . '/' . $source, 1000);
            clearstatcache();
            $this->assertFalse($bundle->isOutdated(), $source);
        }
    }

    /**
     * Releases do not provide all sources
     */
    public function testWithoutSources(): void
    {
        $bundle = new \GaletteEvents\CalendarBundle($this->root);
        touch($this->root . '/' . self::FILES[0], 2000);
        $this->assertTrue($bundle->isBuilt());
        $this->assertFalse($bundle->isOutdated());
    }
}
