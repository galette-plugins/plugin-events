<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents;

use function Safe\filemtime;

/**
 * Calendar JavaScript bundle
 *
 * It is not versioned: updating a development checkout leaves the previous one
 * in place, which may no longer match the pages using it.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CalendarBundle
{
    private const string BUNDLE = '/webroot/js/calendar.bundle.js';

    /** Files the bundle is built from */
    private const array SOURCES = [
        '/js/calendar.js',
        '/package-lock.json',
        '/webpack.config.js',
    ];

    /**
     * Constructor
     *
     * @param string $root Plugin root directory
     */
    public function __construct(private readonly string $root = __DIR__ . '/../..')
    {
    }

    /**
     * Has the bundle been built?
     */
    public function isBuilt(): bool
    {
        return file_exists($this->root . self::BUNDLE);
    }

    /**
     * Has any source changed since the bundle has been built?
     */
    public function isOutdated(): bool
    {
        if (!$this->isBuilt()) {
            return false;
        }

        $built = filemtime($this->root . self::BUNDLE);
        foreach (self::SOURCES as $source) {
            $file = $this->root . $source;
            //releases do not provide all of them
            if (file_exists($file) && filemtime($file) > $built) {
                return true;
            }
        }
        return false;
    }
}
