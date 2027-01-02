<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Api\Actions;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use GaletteEvents\Api\EventNormalizer;
use GaletteEvents\Event;
use GaletteEvents\Filters\EventsList;
use GaletteEvents\Repository\Bookings;
use GaletteEvents\Repository\Events;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Events list
 *
 * Members get the events of the calendar: the ones without group, the ones
 * of their groups and the ones they have booked, whatever their state, so
 * that every listed event has a page. Staff members get them all.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListEvents extends AbstractAction
{
    private const array PERIODS = [
        'upcoming' => Events::FILTER_UPCOMING,
        'past' => Events::FILTER_PAST,
        'all' => Events::FILTER_ANY_PERIOD
    ];

    /**
     * Constructor
     *
     * @param Login           $login       Login of the token owner
     * @param Preferences     $preferences Preferences
     * @param ObjectFactory   $factory     Objects factory
     * @param EventNormalizer $normalizer  Events normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly ObjectFactory $factory,
        private readonly EventNormalizer $normalizer
    ) {
    }

    /**
     * List events
     *
     * Query parameters: page, per_page (up to 100), period: upcoming
     * (default; events that are not over, closest first), past or all
     * (latest first).
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.events.events', pattern: '/events', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $pagination = $this->getPagination($request);
        if ($pagination === null) {
            return $this->invalidPagination($response);
        }
        [$page, $per_page] = $pagination;

        $period = $request->getQueryParams()['period'] ?? 'upcoming';
        if (!is_string($period) || !isset(self::PERIODS[$period])) {
            return $this->problem($response, 400, 'period must be one of upcoming, past or all.');
        }

        $filters = new EventsList($this->preferences);
        $filters->period_filter = self::PERIODS[$period];
        $this->paginate($filters, $page, $per_page);

        $events = $this->factory->make(Events::class, ['filters' => $filters]);
        $list = $events->getVisible();
        //read for the whole page at once
        $ids = array_map(static fn(Event $event): int => (int)$event->getId(), $list);
        $attendees = $events->countAttendees($ids);
        $member = (int)$this->login->id;
        $bookings = $member > 0
            ? $this->factory->make(Bookings::class)->getMemberSelections($member, $ids)
            : [];

        $data = [];
        foreach ($list as $event) {
            $id = (int)$event->getId();
            $data[] = $this->normalizer->normalize(
                event: $event,
                people: $attendees[$id]['total'] ?? 0,
                booking: $bookings[$id] ?? null
            );
        }

        return $this->listPage(
            response: $response,
            filters: $filters,
            data: $data,
            total: $events->getCount(),
            page: $page,
            per_page: $per_page
        );
    }
}
