<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents;

use DI\Attribute\Inject;
use Galette\Access\AccessControl;
use Galette\Access\Permission;
use Galette\Core\Authentication;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Core\Plugins\ApiProviderInterface;
use Galette\Core\Plugins\ConsoleCommandsProviderInterface;
use Galette\Core\Plugins\DashboardProviderInterface;
use Galette\Core\Plugins\InstallableInterface;
use Galette\Core\Plugins\MemberActionProviderInterface;
use Galette\Core\Plugins\MenuProviderInterface;
use Galette\Core\Plugins\NewsProviderInterface;
use Galette\Core\Plugins\PermissionsProviderInterface;
use Galette\Core\Plugins\PreferencesProviderInterface;
use Galette\Core\Plugins\PublicPagesProviderInterface;
use Galette\Core\Plugins\TextsProviderInterface;
use Galette\Entity\Adherent;
use Galette\Core\GalettePlugin;
use Galette\IO\News\Entry;
use Galette\IO\News\Post;
use GaletteEvents\Filters\EventsList;
use GaletteEvents\Repository\Events;
use Laminas\Db\Metadata\Source\Factory;
use Slim\Routing\RouteParser;

/**
 * Galette Events plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class PluginGaletteEvents extends GalettePlugin implements
    InstallableInterface,
    NewsProviderInterface,
    MenuProviderInterface,
    DashboardProviderInterface,
    MemberActionProviderInterface,
    PublicPagesProviderInterface,
    PermissionsProviderInterface,
    PreferencesProviderInterface,
    TextsProviderInterface,
    ConsoleCommandsProviderInterface,
    ApiProviderInterface
{
    /** Version of REST API answers, raised when they change in a way applications cannot cope with */
    public const int API_VERSION = 1;

    #[Inject]
    protected Db $zdb;

    #[Inject]
    protected Login $login;

    #[Inject]
    protected ObjectFactory $factory;

    #[Inject]
    protected AccessControl $accessControl;

    /**
     * Get the version of the plugin endpoints
     */
    public function getApiVersion(): int
    {
        return self::API_VERSION;
    }

    /**
     * Get the permissions the plugin declares
     *
     * Group managers create and edit events of the groups they manage, and
     * book members of those groups; members change their own bookings.
     *
     * @return array<Permission>
     */
    public function getPermissions(): array
    {
        return [
            new Permission(
                name: 'events:edit',
                label: _T('Create and edit events', 'events'),
                level: Authentication::ACCESS_STAFF,
                managers: true
            ),
            new Permission(
                name: 'events:remove',
                label: _T('Remove events', 'events'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'events:bookings',
                label: _T('Book for other members and edit their bookings', 'events'),
                level: Authentication::ACCESS_STAFF,
                managers: true,
                owner: true
            ),
            new Permission(
                name: 'events:booking-remove',
                label: _T('Remove bookings', 'events'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'events:payments',
                label: _T('Manage bookings payments', 'events'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'events:activities',
                label: _T('Manage activities', 'events'),
                level: Authentication::ACCESS_STAFF,
                group: false
            )
        ];
    }

    #[Inject]
    protected Preferences $preferences;

    #[Inject]
    protected RouteParser $routeparser;

    /**
     * Extra menus entries
     *
     * @return array<string, string|array<string, mixed>>
     */
    public function getMenus(): array
    {
        $menus = [];

        if ($this->login->isLogged()) {
            $menus['plugin_events'] = [
                'title' => _T("Events", "events"),
                'icon' => 'calendar alternate',
                'items' => [
                    [
                        'label' => _T('Events', 'events'),
                        'route' => [
                            'name' => 'events_events',
                            'aliases' => ['events_event_add', 'events_event_edit', 'events_event_show']
                        ]
                    ],
                    [
                        'label' => _T('Calendar', 'events'),
                        'route' => [
                            'name' => 'events_calendar',
                        ]
                    ],
                    [
                        'label' => _T('Bookings', 'events'),
                        'route' => [
                            'name' => 'events_bookings',
                            'args' => [
                                'event' => 'all'
                            ],
                            'aliases' => ['events_booking_add', 'events_booking_edit', 'events_my_bookings']
                        ]
                    ],
                ]
            ];
        }

        if ($this->accessControl->can('events:activities')) {
            $menus['plugin_events']['items'] = array_merge(
                $menus['plugin_events']['items'],
                [
                    [
                        'label' => _T('Activities', 'events'),
                        'route' => [
                            'name' => 'events_activities',
                            'aliases' => ['events_activity_add', 'events_activity_edit']
                        ]
                    ]
                ]
            );
        }

        //settings go to the configuration menu, among other plugins ones
        if ($this->login->isAdmin()) {
            $menus['configuration'] = [
                'items' => [
                    [
                        'label' => _T('Events', 'events'),
                        'title' => _T('Events preferences', 'events'),
                        'route' => [
                            'name' => 'events_preferences'
                        ]
                    ]
                ]
            ];
        }

        return $menus;
    }

    /**
     * Extra public menus entries
     *
     * @return array<int, string|array<string, mixed>>
     */
    public function getPublicMenus(): array
    {
        return [
            [
                'label' => _T('Events', 'events'),
                'route' => [
                    'name' => 'events_public'
                ],
                'icon' => 'calendar alternate'
            ]
        ];
    }

    /**
     * Get the public pages the plugin declares
     *
     * @return array<string, array{routes: list<string>, default?: int}>
     */
    public function getPublicPages(): array
    {
        return [
            'events' => ['routes' => ['events_public', 'events_public_feed', 'events_public_event_ics']],
        ];
    }

    /**
     * Get the label of a declared public page
     *
     * @param string $id Page identifier
     */
    public function getPublicPageLabel(string $id): string
    {
        return _T('Events', 'events');
    }

    /**
     * Get current logged-in user dashboards contents
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getMyDashboards(): array
    {
        //super administrator is not a member, its id is 0
        if (!$this->login->id) {
            return [];
        }

        return [
            [
                'label' => _T("My bookings", "events"),
                'title' => _T("Events I have booked", "events"),
                'route' => [
                    'name' => 'events_my_bookings'
                ],
                'image' => 'images/dashboard.svg'
            ]
        ];
    }

    /**
     * Get dashboards contents
     *
     * @return array<int, string|array<string, mixed>>
     */
    public function getDashboards(): array
    {
        return [
            [
                'label' => _T("Calendar", "events"),
                'title' => _T("Events calendar", "events"),
                'route' => [
                    'name' => 'events_calendar'
                ],
                'image' => 'images/dashboard.svg'
            ]
        ];
    }

    /**
     * Get actions contents
     *
     * @param Adherent $member Member instance
     *
     * @return array<int, string|array<string, mixed>>
     */
    public function getListActions(Adherent $member): array
    {
        return [
            [
                'label' => _T("New event booking", "events"),
                'route' => [
                    'name' => 'events_booking_add',
                    'args' => ['id_adh' => $member->id]
                ],
                'icon' => 'calendar alternate grey'
            ],
        ];
    }

    /**
     * Get detailed actions contents
     *
     * @param Adherent $member Member instance
     *
     * @return array<int, string|array<string, mixed>>
     */
    public function getDetailedActions(Adherent $member): array
    {
        return $this->getListActions($member);
    }

    /**
     * Get batch actions contents
     *
     * @return array<int, string|array<string, mixed>>
     */
    public function getBatchActions(): array
    {
        return [];
    }

    /**
     * Get plugin upcoming events
     */
    public function getNews(): ?Entry
    {
        $filters = new EventsList($this->preferences);
        $now = new \DateTime();
        $filters->start_date_filter = $now->format(__('Y-m-d'));
        $events = $this->factory->make(Events::class, ['filters' => $filters]);

        $posts = [];
        $list = $events->getList();
        if (!count($list)) {
            return null;
        }

        foreach ($list as $event) {
            $posts[] = new Post(
                title: $event->getName(),
                url: $this->routeparser->urlFor('events_event_show', ['id' => (string)$event->getId()]),
                date: $event->getPeriod()
            );
        }

        return new Entry(
            _T('Upcoming events', 'events'),
            $posts
        );
    }

    /**
     * Is the plugin fully installed (including database, extra configuration, etc)?
     */
    public function isInstalled(): bool
    {
        return $this->zdb->tableExists(EVENTS_PREFIX . Event::TABLE);
    }

    /**
     * Version of tables installed before plugins versions were recorded
     *
     * Since 1.1, amounts are no longer floating point numbers on PostgreSQL,
     * and foreign keys are named on MySQL. Since 1.2, events have times;
     * since 1.3, they have a capacity.
     */
    public function getLegacyDbVersion(): ?float
    {
        $metadata = Factory::createSourceFromAdapter($this->zdb->db);
        $table = PREFIX_DB . EVENTS_PREFIX . Event::TABLE;
        if ($this->zdb->isPostgres()) {
            $amount = $metadata->getColumn('payment_amount', PREFIX_DB . EVENTS_PREFIX . Booking::TABLE);
            if ($amount->getDataType() === 'real') {
                return 1.0;
            }
        } elseif (!self::hasNamedForeignKeys($this->zdb)) {
            return 1.0;
        }

        $columns = $metadata->getColumnNames($table);
        if (!in_array('begin_time', $columns, strict: true)) {
            return 1.1;
        }
        return in_array('capacity', $columns, strict: true) ? null : 1.2;
    }

    /**
     * Do MySQL foreign keys have the names given since 1.1?
     *
     * Laminas metadata are not used: MariaDB 12 names keys "1", "2"... in every
     * table, and they mix up the ones of all tables.
     *
     * @param Db $zdb Database instance
     */
    public static function hasNamedForeignKeys(Db $zdb): bool
    {
        $table = PREFIX_DB . EVENTS_PREFIX . Booking::TABLE;
        $keys = $zdb->queryRows(
            'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
            . " AND TABLE_NAME = '$table' AND CONSTRAINT_NAME = '{$table}_id_event_fkey'"
        );
        return $keys->count() > 0;
    }

    /**
     * Get the preferences the plugin declares
     *
     * @return array<string, array<string, mixed>>
     */
    public function getPreferences(): array
    {
        return EventsPreferences::getSchema();
    }

    /**
     * Get default emails texts
     *
     * @return list<array{tref: string, tsubject: string, tbody: string, tcomment: string}>
     */
    public function getTexts(): array
    {
        return Notifier::getTexts();
    }

    /**
     * Get patterns emails texts may use
     *
     * @return array<string, array{title: string, pattern: string}>
     */
    public function getTextsPatterns(): array
    {
        return Notifier::getPatterns();
    }

    /**
     * Get console commands
     *
     * @return list<class-string<\Galette\Console\Command\AbstractCommand>>
     */
    public function getConsoleCommands(): array
    {
        return [Console\Reminders::class];
    }
}
