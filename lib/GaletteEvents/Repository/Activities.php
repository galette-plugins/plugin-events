<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Repository;

use Analog\Analog;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use GaletteEvents\Activity;
use GaletteEvents\Filters\ActivitiesList;
use Laminas\Db\Sql\Predicate\Expression;

/**
 * Activities
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Activities extends AbstractRepository
{
    protected const string PK = Activity::PK;
    protected const string ALIAS = 'ac';

    /** @var ActivitiesList */
    protected \Galette\Core\Pagination $filters;

    public const int ORDERBY_DATE = 0;
    public const int ORDERBY_NAME = 1;

    /**
     * Constructor
     *
     * @param Db              $zdb         Database instance
     * @param Login           $login       Login instance
     * @param History         $history     History instance
     * @param Preferences     $preferences Preferences instance
     * @param ObjectFactory   $factory     Object factory
     * @param ?ActivitiesList $filters     Filtering
     */
    public function __construct(
        Db $zdb,
        Login $login,
        History $history,
        Preferences $preferences,
        ObjectFactory $factory,
        ?ActivitiesList $filters = null
    ) {
        parent::__construct(
            zdb: $zdb,
            login: $login,
            history: $history,
            preferences: $preferences,
            factory: $factory,
            entity: 'Activity',
            filters: $filters ?? new ActivitiesList($preferences)
        );
    }

    /**
     * Get activities list
     *
     * @return array<int, Activity>
     */
    public function getList(): array
    {
        try {
            $select = $this->zdb->select(EVENTS_PREFIX . Activity::TABLE, 'ac');
            $this->proceedCount($select);
            $select->order($this->buildOrderClause());
            $this->filters->setLimits($select);

            $activities = [];
            foreach ($this->zdb->execute($select) as $row) {
                $activities[] = $this->factory->make(Activity::class, ['args' => $row]);
            }
            return $activities;
        } catch (\Exception $e) {
            Analog::log(
                'Cannot list activities | ' . $e->getMessage(),
                Analog::WARNING
            );
            throw $e;
        }
    }

    /**
     * Find an active activity from its name, whatever its case
     *
     * @param string $name Activity name
     *
     * @return ?int Activity ID
     */
    public function findActive(string $name): ?int
    {
        $select = $this->zdb->select(EVENTS_PREFIX . Activity::TABLE, 'ac');
        $select->columns([Activity::PK, 'name']);
        $select->where(['ac.is_active' => 1]);
        $select->where(new Expression('LOWER(ac.name) = ?', [mb_strtolower($name)]));
        $select->order('ac.' . Activity::PK);
        foreach ($this->zdb->execute($select) as $row) {
            //MySQL and MariaDB ignore accents: "Marche" is not "Marché"
            if (mb_strtolower((string)$row['name']) === mb_strtolower($name)) {
                return (int)$row[Activity::PK];
            }
        }
        return null;
    }

    /**
     * Builds the order clause
     *
     * @return array<string> SQL ORDER clauses
     */
    private function buildOrderClause(): array
    {
        $column = match ($this->filters->orderby) {
            self::ORDERBY_NAME => 'ac.name',
            default => 'ac.creation_date',
        };
        return [$column . ' ' . $this->filters->getDirection()];
    }
}
