<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Updates;

use Galette\Updater\AbstractUpdater;
use GaletteEvents\PluginGaletteEvents;

use function Safe\file_get_contents;

/**
 * Galette Events 1.2 upgrade script
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo12 extends AbstractUpdater
{
    protected ?string $db_version = '1.2';

    /**
     * Main constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->setSqlScripts($this->db_version);
    }

    /**
     * Pre update instructions
     *
     * On MariaDB 12, tables older than 1.1 were recorded as 1.1 ones: the SQL
     * script needs the foreign keys names 1.1 brings, run the missed script first.
     */
    protected function preUpdate(): bool
    {
        if ($this->zdb->isPostgres() || PluginGaletteEvents::hasNamedForeignKeys($this->zdb)) {
            return true;
        }
        return $this->installer->executeSql(
            $this->zdb,
            file_get_contents(__DIR__ . '/upgrade-to-1.1-mysql.sql') . "\n"
        );
    }

    /**
     * Update instructions
     */
    protected function update(): bool
    {
        return true;
    }
}
