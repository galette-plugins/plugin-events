<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\tests\units;

use Galette\Entity\Group;
use Galette\Tests\GaletteTestCase;
use GaletteEvents\Booking;
use GaletteEvents\Event;
use GaletteEvents\tests\EventsFixtures;
use Laminas\Db\Adapter\Adapter;

/**
 * Plugin class tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginGaletteEvents extends GaletteTestCase
{
    use EventsFixtures;

    protected int $seed = 20260926101512;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        $this->cleanEvents();
        parent::tearDown();
    }

    /**
     * Get plugin instance
     */
    private function getPlugin(): \GaletteEvents\PluginGaletteEvents
    {
        return $this->container->get(\GaletteEvents\PluginGaletteEvents::class);
    }

    /**
     * Get routes names of menus entries
     *
     * @param array<string|int, mixed> $menus Menus
     *
     * @return array<string, array<string>>
     */
    private function getMenusRoutes(array $menus): array
    {
        $routes = [];
        foreach ($menus as $section => $menu) {
            $routes[$section] = array_map(
                fn(array $item): string => $item['route']['name'],
                $menu['items']
            );
        }
        return $routes;
    }

    /**
     * Test menus
     */
    public function testMenus(): void
    {
        $plugin = $this->getPlugin();
        $this->assertSame([], $plugin->getMenus());

        $this->getMemberOne();
        $this->assertTrue($this->login->login($this->dataAdherentOne()['login_adh'], $this->dataAdherentOne()['mdp_adh']));
        $this->assertSame(
            ['plugin_events' => ['events_events', 'events_calendar', 'events_bookings']],
            $this->getMenusRoutes($plugin->getMenus())
        );
        $this->login->logout();

        $this->logSuperAdmin();
        $this->assertSame(
            ['plugin_events' => ['events_events', 'events_calendar', 'events_bookings', 'events_activities']],
            $this->getMenusRoutes($plugin->getMenus())
        );
    }

    /**
     * Dashboards and actions
     */
    public function testDashboardsAndActions(): void
    {
        $plugin = $this->getPlugin();
        $this->assertSame([], $plugin->getPublicMenus());
        $this->assertSame([], $plugin->getMyDashboards());
        $this->assertSame([], $plugin->getBatchActions());

        $dashboards = $plugin->getDashboards();
        $this->assertCount(1, $dashboards);
        $this->assertSame(['name' => 'events_calendar'], $dashboards[0]['route']);

        $member = $this->getMemberOne();
        $expected = [
            'name' => 'events_booking_add',
            'args' => ['id_adh' => $member->id]
        ];
        $actions = $plugin->getListActions($member);
        $this->assertCount(1, $actions);
        $this->assertSame($expected, $actions[0]['route']);
        $this->assertSame($actions, $plugin->getDetailedActions($member));
    }

    /**
     * News list upcoming events current user can see
     */
    public function testNews(): void
    {
        $plugin = $this->getPlugin();
        $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $other = $this->createGroup('Other group', [], [$member_two]);

        $this->logMember($this->dataAdherentOne());
        $this->assertNull($plugin->getNews());

        $this->insertEvent('Upcoming event', ['begin_date' => date('Y-m-d', strtotime('+2 days'))]);
        $this->insertEvent('Closed event', ['is_open' => false]);
        $this->insertEvent('Other group event', ['id_group' => $other->getId()]);
        $this->insertEvent(
            'Past event',
            ['begin_date' => date('Y-m-d', strtotime('-2 days')), 'end_date' => date('Y-m-d', strtotime('-1 day'))]
        );

        $news = $plugin->getNews();
        $this->assertInstanceOf(\Galette\IO\News\Entry::class, $news);
        $this->assertSame('Upcoming events', $news->getTitle());
        $this->assertSame(
            [['Upcoming event', date('Y-m-d', strtotime('+2 days'))]],
            array_map(fn(\Galette\IO\News\Post $post): array => [$post->getTitle(), $post->getDate()], $news->getPosts())
        );
    }

    /**
     * Plugin is installed once its tables exist
     */
    public function testIsInstalled(): void
    {
        $this->assertTrue($this->getPlugin()->isInstalled());
    }

    /**
     * Test tables installed from current scripts are not taken for legacy ones
     */
    public function testGetLegacyDbVersion(): void
    {
        $this->assertNull($this->getPlugin()->getLegacyDbVersion());
    }

    /**
     * Test MySQL tables older than 1.1 are recognized, whatever the server names their foreign keys
     */
    public function testGetLegacyDbVersionUnnamedKeys(): void
    {
        if ($this->zdb->isPostgres()) {
            $this->markTestSkipped('Foreign keys names matter on MySQL only.');
        }

        //MariaDB 12 uses the same names in all tables, change several of them
        $keys = [
            [Event::TABLE, Group::PK, PREFIX_DB . Group::TABLE, 'RESTRICT'],
            [Booking::TABLE, Event::PK, PREFIX_DB . EVENTS_PREFIX . Event::TABLE, 'CASCADE'],
        ];
        //altering tables would commit the transaction of the test
        $this->zdb->rollback();
        try {
            foreach ($keys as [$table, $column, $reference, $on_delete]) {
                $this->replaceForeignKey($table, $column, $reference, $on_delete, named: false);
            }
            $this->assertSame(1.0, $this->getPlugin()->getLegacyDbVersion());
        } finally {
            foreach ($keys as [$table, $column, $reference, $on_delete]) {
                $this->replaceForeignKey($table, $column, $reference, $on_delete, named: true);
            }
            $this->zdb->beginTransaction();
        }
        $this->assertNull($this->getPlugin()->getLegacyDbVersion());
    }

    /**
     * Replace a MySQL foreign key
     *
     * @param string $table     Table name, without prefixes
     * @param string $column    Column name
     * @param string $reference Referenced table name, with prefixes
     * @param string $on_delete Action on delete
     * @param bool   $named     Give the key its name, or let the server choose
     */
    private function replaceForeignKey(
        string $table,
        string $column,
        string $reference,
        string $on_delete,
        bool $named
    ): void {
        $table = PREFIX_DB . EVENTS_PREFIX . $table;
        $current = $this->zdb->db->query(
            'SELECT CONSTRAINT_NAME AS name FROM information_schema.KEY_COLUMN_USAGE'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'"
            . " AND COLUMN_NAME = '$column' AND REFERENCED_TABLE_NAME IS NOT NULL",
            Adapter::QUERY_MODE_EXECUTE
        )->current()['name'];
        $this->zdb->db->query("ALTER TABLE $table DROP FOREIGN KEY `$current`", Adapter::QUERY_MODE_EXECUTE);
        $this->zdb->db->query(
            "ALTER TABLE $table ADD " . ($named ? "CONSTRAINT {$table}_{$column}_fkey " : '')
            . "FOREIGN KEY ($column) REFERENCES $reference ($column) ON DELETE $on_delete ON UPDATE CASCADE",
            Adapter::QUERY_MODE_EXECUTE
        );
    }
}
