<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\Crud;

use Galette\Controllers\Attributes\Route;
use Galette\Middleware\PublicPages;
use ArrayObject;
use Galette\Repository\Groups;
use Galette\Core\Galette;
use Galette\Core\Pagination;
use GaletteEvents\Filters\EventsList;
use Galette\Entity\Adherent;
use GaletteEvents\CalendarBundle;
use GaletteEvents\Booking;
use GaletteEvents\Filters\BookingsList;
use GaletteEvents\Repository\Bookings;
use GaletteEvents\Activity;
use GaletteEvents\Repository\Activities;
use GaletteEvents\Event;
use GaletteEvents\Feeds;
use GaletteEvents\Ics;
use GaletteEvents\Viewer;
use GaletteEvents\NotFoundException;
use GaletteEvents\Notifier;
use GaletteEvents\Repository\Events;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Events controller
 *
 * @category  Controllers
 * @name      EventsController
 * @author    Johan Cwiklinski <johan@x-tnd.be>
 * @copyright 2021-2025 The Galette Team
 * @license   http://www.gnu.org/licenses/gpl-3.0.html GPL License 3.0 or (at your option) any later version
 * @link      https://galette.eu
 * @since     2021-05-09
 *
 * @extends AbstractController<EventsList>
 */

#[Route(
    name: 'filter-eventslist',
    pattern: '/events/filter',
    methods: 'POST',
    handler: 'filter'
)]
#[Route(
    name: 'events_remove_event',
    pattern: '/event/remove/{id:\d+}',
    handler: 'confirmDelete'
)]
#[Route(
    name: 'events_do_remove_event',
    pattern: '/event/remove[/{id:\d+}]',
    methods: 'POST',
    handler: 'delete'
)]
class EventsController extends AbstractController
{
    /** Ended events kept in calendar subscriptions */
    public const int FEED_PAST_MONTHS = 12;

    /**
     * Entity name, for session keys and logs
     */
    protected function getEntityName(): string
    {
        return 'event';
    }

    /**
     * List name, for filters session key
     */
    protected function getListName(): string
    {
        return 'events';
    }

    /**
     * Create empty list filters
     */
    protected function createFilters(): Pagination
    {
        return new EventsList($this->preferences);
    }

    /**
     * Get the message for an event that does not exist
     *
     * @param int $id Requested event identifier
     */
    protected function getNotFoundMessage(int $id): string
    {
        return sprintf(
            //TRANS: %1$s is the event identifier
            _T('No event #%1$s.', 'events'),
            $id
        );
    }

    /**
     * Apply posted events filters
     *
     * @param EventsList          $filters Filters
     * @param array<string,mixed> $post    Posted values
     */
    protected function applyPostedFilters(Pagination $filters, array $post): void
    {
        foreach (['name_filter', 'group_filter', 'open_filter', 'period_filter'] as $name) {
            if (isset($post[$name])) {
                $filters->$name = $post[$name];
            }
        }

        foreach (['start_date_filter', 'end_date_filter'] as $name) {
            if (isset($post[$name])) {
                try {
                    $filters->$name = $post[$name];
                } catch (\RuntimeException $e) {
                    // no log: filters have already logged the wrong date
                    $this->flash->addMessage('error_detected', $e->getMessage());
                }
            }
        }
    }

    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'events_event_add',
        pattern: '/event/add'
    )]
    public function add(Request $request, Response $response): Response
    {
        return $this->edit(request: $request, response: $response, id: null, action: 'add');
    }

    /**
     * Add action
     */
    #[Route(
        name: 'events_storeevent_add',
        pattern: '/event/add',
        methods: 'POST'
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        return $this->doEdit(request: $request, response: $response, id: null, action: 'add');
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * List page
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param string|int|null $value  Value of the option
     */
    #[Route(
        name: 'events_events',
        pattern: '/events[/{option:page|order}/{value:\d+}]'
    )]
    public function list(Request $request, Response $response, ?string $option = null, string|int|null $value = null): Response
    {
        $filters = $this->getFilters($option, $value);
        $events = $this->factory->make(Events::class, ['filters' => $filters]);

        return $this->renderList(
            response: $response,
            template: 'events',
            filters: $filters,
            params: [
                'page_title'            => _T("Events management", "events"),
                'events'                => $events->getList(),
                'nb_events'             => $events->getCount(),
                'groups'                => $this->factory->make(Groups::class)->getList(),
                'require_calendar'      => true,
            ]
        );
    }

    /**
     * Calendar view
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param string|int|null $value  Value of the option
     */
    #[Route(
        name: 'events_calendar',
        pattern: '/events/calendar[/{option:page|order}/{value:\d+}]'
    )]
    public function calendar(
        Request $request,
        Response $response,
        ?string $option = null,
        string|int|null $value = null
    ): Response {
        //check if JS has been generated
        $bundle = new CalendarBundle();
        if (!$bundle->isBuilt()) {
            $this->flash->addMessageNow(
                'error_detected',
                _T('Javascript libraries has not been built!', 'events')
            );
        }
        $this->warnOutdatedBundle($bundle);

        //calendar subscription, for members only
        $viewer = Viewer::fromLogin($this->login, $this->zdb);
        $token = $viewer->id === null ? null : (new Feeds($this->zdb))->getToken($viewer->id);

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('calendar'),
            [
                'page_title'            => _T("Events calendar", "events"),
                'require_dialog'        => true,
                'module_id'             => $this->getModuleId(),
                'can_subscribe'         => $viewer->id !== null,
                'feed_urls'             => $token === null ? null : $this->getFeedUrls($token),
                'show_subscription'     => isset($request->getQueryParams()['subscription']),
            ]
        );
        return $response;
    }

    /**
     * Subscription URLs of a calendar
     *
     * @param string $token Subscription token
     *
     * @return array{https: string, webcal: string}
     */
    private function getFeedUrls(string $token): array
    {
        return $this->getSubscriptionUrls($this->routeparser->urlFor('events_feed', ['token' => $token]));
    }

    /**
     * Absolute subscription URLs, for browsers and calendar applications
     *
     * @param string $path Path of the subscription route
     *
     * @return array{https: string, webcal: string}
     */
    private function getSubscriptionUrls(string $path): array
    {
        $url = rtrim($this->preferences->getURL(), '/') . $path;
        return [
            'https'     => $url,
            'webcal'    => (string)preg_replace('#^https?://#', 'webcal://', $url),
        ];
    }

    /**
     * Get, or create, the calendar subscription of logged-in member
     *
     * From the calendar script, its addresses are returned: the calendar
     * application can then be opened while the click that asked for it counts.
     */
    #[Route(
        name: 'events_feed_subscribe',
        pattern: '/events/feed',
        methods: 'POST'
    )]
    public function subscribe(Request $request, Response $response): Response
    {
        if ($request->getHeaderLine('X-Requested-With') === 'XMLHttpRequest') {
            $viewer = Viewer::fromLogin($this->login, $this->zdb);
            if ($viewer->id === null) {
                return $this->withJson($response, [], 403);
            }
            $token = (new Feeds($this->zdb))->getOrCreateToken($viewer->id);
            return $this->withJson($response, $this->getFeedUrls($token));
        }
        return $this->storeFeedToken($response, regenerate: false);
    }

    /**
     * Change calendar subscription of logged-in member
     */
    #[Route(
        name: 'events_feed_regenerate',
        pattern: '/events/feed/regenerate',
        methods: 'POST'
    )]
    public function regenerateFeed(Request $request, Response $response): Response
    {
        return $this->storeFeedToken($response, regenerate: true);
    }

    /**
     * Create or change calendar subscription token of logged-in member
     *
     * @param bool $regenerate Replace an existing token
     */
    private function storeFeedToken(Response $response, bool $regenerate): Response
    {
        $viewer = Viewer::fromLogin($this->login, $this->zdb);
        if ($viewer->id === null) {
            //superadmin is not a member
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('events_calendar')
            );
        }

        $feeds = new Feeds($this->zdb);
        $successes = [];
        if ($regenerate) {
            $feeds->regenerate($viewer->id);
            $successes[] = _T(
                'Your subscription address has been changed: calendar applications subscribed to the previous one no longer get updates.',
                'events'
            );
        } else {
            $feeds->getOrCreateToken($viewer->id);
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('events_calendar') . '?subscription',
            successes: $successes
        );
    }

    /**
     * Calendar subscription, as fetched by calendar applications, without session
     *
     * Unknown tokens and inactive members get the same answer.
     *
     * @param string $token Subscription token
     */
    #[Route(
        name: 'events_feed',
        pattern: '/events/feed/{token:' . Feeds::TOKEN_PATTERN . '}.ics',
        requiresAuth: false
    )]
    public function feed(Request $request, Response $response, string $token): Response
    {
        $id = (new Feeds($this->zdb))->getMember($token);
        $member = $id === null ? null : $this->factory->make(Adherent::class, ['args' => $id]);
        if ($member === null || !$member->isActive()) {
            return $response->withStatus(404);
        }

        //descriptions are in the member language
        $this->i18n->changeLanguage($member->language);

        $events = $this->factory->make(Events::class);
        $list = $events->getFeed(
            Viewer::fromMember($member),
            (new \DateTimeImmutable('-' . self::FEED_PAST_MONTHS . ' months'))->format('Y-m-d')
        );

        return $this->writeFeed($response, $list, 'private');
    }

    /**
     * Write a calendar subscription
     *
     * @param array<Event> $events Events
     * @param string       $cache  Cache-Control visibility, public or private
     */
    private function writeFeed(Response $response, array $events, string $cache): Response
    {
        $ics = new Ics($this->preferences, $this->routeparser);
        $name = $this->preferences->pref_nom . ' – ' . _T('Events', 'events');
        $response->getBody()->write($ics->getCalendar($events, $name)->serialize());
        return $response
            ->withHeader('Content-Type', Ics::CONTENT_TYPE)
            ->withHeader('Content-Disposition', 'inline; filename="events.ics"')
            ->withHeader('Cache-Control', $cache . ', no-cache');
    }

    /**
     * Tell developers the calendar bundle has to be built again
     */
    private function warnOutdatedBundle(CalendarBundle $bundle): void
    {
        if (Galette::isDebugEnabled() && $bundle->isOutdated()) {
            $this->flash->addMessageNow(
                'warning_detected',
                //for developers only, not to be translated
                'Calendar JavaScript bundle is outdated, run "npm ci && npm run build" from the plugin directory.'
            );
        }
    }

    /**
     * Public events page
     */
    #[Route(
        name: 'events_public',
        pattern: '/public/events',
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicList(Request $request, Response $response): Response
    {
        $events = $this->factory->make(Events::class);
        $list = $events->getPublic(date('Y-m-d'));

        $calendar_events = [];
        foreach ($list as $event) {
            $calendar_events[] = [
                'id'                => (string)$event->getId(),
                'title'             => $event->getName(),
                'backgroundColor'   => $event->getColor(),
                'borderColor'       => $event->getColor(),
                'textColor'         => $event->getForegroundColor(),
                'popup'             => $this->view->fetch($this->getTemplate('event_popup'), ['event' => $event]),
            ] + $event->getCalendarBounds();
        }

        $bundle = new CalendarBundle();
        $this->warnOutdatedBundle($bundle);

        $this->view->render(
            $response,
            $this->getTemplate('public_events'),
            [
                'page_title'        => _T('Events', 'events'),
                'module_id'         => $this->getModuleId(),
                'events'            => $this->getPublicItems($list),
                'calendar_events'   => $calendar_events,
                'has_calendar'      => $bundle->isBuilt(),
                'feed_urls'         => $this->getSubscriptionUrls($this->routeparser->urlFor('events_public_feed')),
            ]
        );
        return $response;
    }

    /**
     * Public events, with the parts of their begin date their list shows
     *
     * @param array<Event> $events Events
     *
     * @return list<array{event: Event, month: string, weekday: string, day: string, month_short: string}>
     */
    private function getPublicItems(array $events): array
    {
        $format = fn(string $pattern): \IntlDateFormatter => new \IntlDateFormatter(
            locale: $this->i18n->getLongID(),
            dateType: \IntlDateFormatter::FULL,
            timeType: \IntlDateFormatter::NONE,
            timezone: \date_default_timezone_get(),
            calendar: \IntlDateFormatter::GREGORIAN,
            pattern: $pattern
        );
        $formatters = [
            'month'         => $format('LLLL y'),
            'weekday'       => $format('EEE'),
            'day'           => $format('d'),
            'month_short'   => $format('LLL'),
        ];

        $items = [];
        foreach ($events as $event) {
            $date = new \DateTimeImmutable($event->getBeginDate());
            $item = ['event' => $event];
            foreach ($formatters as $key => $formatter) {
                $item[$key] = (string)$formatter->format($date);
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * Download a public event as an iCalendar file
     *
     * @param int $id Event id
     */
    #[Route(
        name: 'events_public_event_ics',
        pattern: '/public/event/{id:\d+}/ics',
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicIcs(Request $request, Response $response, int $id): Response
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
        } catch (NotFoundException) {
            return $response->withStatus(404);
        }

        //same answer as a missing event, not to disclose it exists
        if (!$event->isPublic()) {
            return $response->withStatus(404);
        }

        $ics = new Ics($this->preferences, $this->routeparser);
        $response->getBody()->write($ics->getCalendar([$event])->serialize());
        return $response
            ->withHeader('Content-Type', Ics::CONTENT_TYPE)
            ->withHeader('Content-Disposition', 'attachment; filename="' . Ics::getFilename($event) . '"');
    }

    /**
     * Public events calendar subscription
     */
    #[Route(
        name: 'events_public_feed',
        pattern: '/public/events.ics',
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicFeed(Request $request, Response $response): Response
    {
        $events = $this->factory->make(Events::class);
        return $this->writeFeed(
            $response,
            $events->getPublic((new \DateTimeImmutable('-' . self::FEED_PAST_MONTHS . ' months'))->format('Y-m-d')),
            'public'
        );
    }

    /**
     * Calendar view
     */
    #[Route(
        name: 'ajax-events_calendar',
        pattern: '/ajax/events/calendar'
    )]
    public function ajaxCalendar(Request $request, Response $response): Response
    {
        $get = $request->getQueryParams();
        $start = strtotime((string)($get['start'] ?? ''));
        $end = strtotime((string)($get['end'] ?? ''));
        if ($start === false || $end === false) {
            return $this->withJson($response, [], 400);
        }

        $filters = new EventsList($this->preferences);
        $filters->calendar_filter = true;
        $filters->start_date_filter = date(__("Y-m-d"), $start);
        $filters->end_date_filter = date(__("Y-m-d"), $end);

        $events = $this->factory->make(Events::class, ['filters' => $filters]);
        $list = $events->getList(bookable: false, fullcalendar: true);

        $mine = $this->getOwnBookings();
        foreach ($list as $row) {
            if ($row instanceof ArrayObject) {
                $this->completeCalendarRow($row, $mine[(int)$row[Event::PK]] ?? null);
            }
        }

        return $this->withJson($response, $list);
    }

    /**
     * Get bookings of the current member, by event
     *
     * @return array<int, Booking>
     */
    private function getOwnBookings(): array
    {
        $mine = [];
        if ($this->login->id) {
            foreach ($this->factory->make(Bookings::class)->getMemberBookings($this->login->id) as $booking) {
                $mine[(int)$booking->getEventId()] = $booking;
            }
        }
        return $mine;
    }

    /**
     * Add what the calendar displays to an event: popup, window, and links current user can use
     *
     * @param ArrayObject<string, mixed> $row     Event, as listed for the calendar
     * @param ?Booking                   $booking Booking of the current member
     */
    private function completeCalendarRow(ArrayObject $row, ?Booking $booking): void
    {
        $event = $this->factory->make(Event::class, ['args' => (int)$row[Event::PK]]);
        $manage = $this->accessControl->can('events:bookings', $event);
        $capacity = $event->getCapacity();
        $places_left = $capacity === null ? null : max(0, $capacity - $row['attendees']);

        $attendees = null;
        if ($manage) {
            $attendees = (string)$row['attendees'];
            if ($row['attendees'] > 0) {
                //TRANS: %1$s is the number of paid attendees
                $attendees .= ' (' . sprintf(_T('%1$s paid', 'events'), $row['paid_attendees']) . ')';
            }
        }
        //only those who manage the event get figures
        unset($row['attendees'], $row['paid_attendees']);

        $data = [
            'event'         => $event,
            'booking'       => $booking,
            'places_left'   => $places_left,
            'restricted'    => true
        ];
        $row['popup'] = $this->view->fetch($this->getTemplate('event_popup'), $data);
        $row['description'] = $this->view->fetch(
            $this->getTemplate('event_details'),
            $data + ['attendees' => $attendees]
        );

        $id = (string)$event->getId();
        $row['show_url'] = $this->routeparser->urlFor('events_event_show', ['id' => $id]);
        if ($row['can_edit']) {
            $row['edit_url'] = $this->routeparser->urlFor('events_event_edit', ['id' => $id]);
        }

        $add_url = $this->routeparser->urlFor('events_booking_add') . '?event=' . $id;
        $can_book = $this->factory->make(Booking::class)->canBook($event);
        if ($manage) {
            if ($can_book) {
                $row['booking_url'] = $add_url;
                $row['booking_label'] = _T('New booking', 'events');
            }
        } elseif ($booking !== null) {
            if ($booking->canEdit($this->login)) {
                $row['booking_url'] = $this->routeparser->urlFor('events_booking_edit', ['id' => (string)$booking->getId()]);
                $row['booking_label'] = _T('Edit my booking', 'events');
            }
        } elseif ($places_left !== 0 && $can_book) {
            $row['booking_url'] = $add_url;
            $row['booking_label'] = _T('Book', 'events');
        }
    }

    /**
     * Event page
     *
     * @param int $id Event id
     */
    #[Route(
        name: 'events_event_show',
        pattern: '/event/{id:\d+}'
    )]
    public function show(Request $request, Response $response, int $id): Response
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
        } catch (NotFoundException) {
            return $this->redirectNotFound($response, $id);
        }

        //same answer as a missing event, not to disclose it exists
        if (!$event->canShow($this->login)) {
            return $this->redirectNotFound($response, $id);
        }

        $filters = new BookingsList($this->preferences);
        $filters->event_filter = $id;
        $bookings = $this->factory->make(Bookings::class, ['filters' => $filters]);

        $this->view->render(
            $response,
            $this->getTemplate('event_show'),
            [
                'page_title'    => $event->getName(),
                'event'         => $event,
                'booking'       => $this->login->id ? $bookings->getMemberBooking($event, $this->login->id) : null,
                'places_left'   => $event->getPlacesLeft(),
                'can_book'      => $this->factory->make(Booking::class)->canBook($event),
                'summary'       => $this->accessControl->can('events:bookings', $event) ? $bookings->getSummary() : null,
            ]
        );
        return $response;
    }

    /**
     * Download an event as an iCalendar file
     *
     * @param int $id Event id
     */
    #[Route(
        name: 'events_event_ics',
        pattern: '/event/{id:\d+}/ics'
    )]
    public function ics(Request $request, Response $response, int $id): Response
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
        } catch (NotFoundException) {
            return $this->redirectNotFound($response, $id);
        }

        //same answer as a missing event, not to disclose it exists
        if (!$event->canShow($this->login)) {
            return $this->redirectNotFound($response, $id);
        }

        $ics = new Ics($this->preferences, $this->routeparser);
        $response->getBody()->write($ics->getCalendar([$event])->serialize());
        return $response
            ->withHeader('Content-Type', Ics::CONTENT_TYPE)
            ->withHeader('Content-Disposition', 'attachment; filename="' . Ics::getFilename($event) . '"');
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int|null $id     Model id
     * @param string   $action Action
     */
    #[Route(
        name: 'events_event_edit',
        pattern: '/event/edit/{id:\d+}'
    )]
    public function edit(Request $request, Response $response, ?int $id = null, string $action = 'edit'): Response
    {
        $event = $this->factory->make(Event::class);
        $can = $event->canCreate($this->login);

        if ($id !== null) {
            try {
                $event->load($id);
            } catch (NotFoundException) {
                return $this->redirectNotFound($response, $id);
            }
            $can = $event->canEdit($this->login);
        }

        //check if logged-in user can edit event
        if (!$can) {
            return $this->redirectForbidden($response, $event->getId());
        }

        //values posted before an error, or before activities have been changed
        $values = $this->pullFormValues($this->getFormName($event->getId()));
        if ($values !== null) {
            $event->check($values);
        }

        return $this->renderForm(
            $response,
            $event,
            $event->getId() !== null
                ? sprintf('%1$s - %2$s', _T("Event", "events"), $event->getName())
                : _T("New event", "events")
        );
    }

    /**
     * Form of a new event, filled from an existing one
     *
     * @param int $id Event to duplicate
     */
    #[Route(
        name: 'events_event_duplicate',
        pattern: '/event/duplicate/{id:\d+}'
    )]
    public function duplicate(Request $request, Response $response, int $id): Response
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
        } catch (NotFoundException) {
            return $this->redirectNotFound($response, $id);
        }
        if (!$event->canEdit($this->login) || !$event->canCreate($this->login)) {
            return $this->redirectForbidden($response, $id);
        }

        return $this->renderForm(
            $response,
            $event->duplicate(),
            sprintf(
                //TRANS: %1$s is the name of the event that is duplicated
                _T('New event, from %1$s', 'events'),
                $event->getName()
            )
        );
    }

    /**
     * Render event form
     *
     * @param Event  $event Event
     * @param string $title Page title
     */
    private function renderForm(Response $response, Event $event, string $title): Response
    {
        //Groups
        $groups = $this->factory->make(Groups::class);
        $groups_list = $groups->getList();

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('event'),
            [
                'page_title'        => $title,
                'event'             => $event,
                'require_calendar'  => true,
                // pseudo random int
                'time'              => time(),
                'groups'            => $groups_list,
            ]
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param null|int $id     Model id for edit
     * @param string   $action Either add or edit
     */
    #[Route(
        name: 'events_storeevent_edit',
        pattern: '/event/edit/{id:\d+}',
        methods: 'POST'
    )]
    public function doEdit(Request $request, Response $response, ?int $id = null, string $action = 'edit'): Response
    {
        $post = $request->getParsedBody();
        $event = $this->factory->make(Event::class);
        $can = $event->canCreate($this->login);
        if (!empty($post['id'])) {
            try {
                $event->load((int)$post['id']);
            } catch (NotFoundException) {
                return $this->redirectNotFound($response, (int)$post['id']);
            }
            $can = $event->canEdit($this->login);
        }

        //check if logged-in user can edit event
        if (!$can) {
            return $this->redirectForbidden($response, $event->getId());
        }

        $success_detected = [];
        $warning_detected = [];
        $error_detected = [];
        $goto_list = true;

        if (isset($post['create_activity'])) {
            $post = $this->createActivity($post, $error_detected);
        }

        $known = $event->getAnnounced();
        // Validation
        $valid = $event->check($post);

        if (isset($post['add_activity']) || isset($post['remove_activity'])) {
            //activities are changed on a form that may not be complete yet, event is stored later
            $goto_list = false;
            if (isset($post['add_activity'])) {
                if (isset($event->getActivities()[(int)($post['attach_activity'] ?? 0)])) {
                    $success_detected[] = _T("Activity has been attached to event.", "events");
                    $warning_detected[] = _T('Do not forget to store the event', 'events');
                } else {
                    $error_detected[] = _T("Please choose an activity to add", "events");
                }
            } else {
                $success_detected[] = _T("Activity has been detached from event.", "events");
                $warning_detected[] = _T('Do not forget to store the event', 'events');
            }
        } elseif (!$valid) {
            $error_detected = array_merge($error_detected, $event->getErrors());
        } elseif (isset($post['save'])) {
            $this->storeEntity(
                entity: $event,
                added: _T("New event has been successfully added.", "events"),
                modified: _T("Event has been modified.", "events"),
                failed: _T("An error occurred while storing the event.", "events"),
                successes: $success_detected,
                errors: $error_detected
            );
            $success_detected = $this->notifyAttendees($event, $known, $success_detected);
        } else {
            $goto_list = false;
        }

        if (count($error_detected) == 0 && $goto_list) {
            $redirect_url = $this->routeparser->urlFor('events_events');
        } else {
            $this->keepFormValues($this->getFormName($event->getId()), $post);
            $redirect_url = $event->getId() !== null
                ? $this->routeparser->urlFor('events_event_edit', ['id' => (string)$event->getId()])
                : $this->routeparser->urlFor('events_event_add');
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            warnings: $warning_detected,
            errors: $error_detected
        );
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Tell attendees when dates or place of a stored event have changed
     *
     * @param Event                 $event     Event
     * @param array{string, string} $known     What attendees know
     * @param list<string>          $successes Success messages, none if event has not been stored
     *
     * @return list<string> Success messages
     */
    private function notifyAttendees(Event $event, array $known, array $successes): array
    {
        if ($successes === [] || $known === $event->getAnnounced()) {
            return $successes;
        }
        $sent = $this->notifier->notifyAll(
            Notifier::TEXT_EVENT_CHANGED,
            $this->factory->make(Bookings::class)->getEventBookings($event)
        );
        if ($sent > 0) {
            $successes[] = str_replace(
                '%1$s',
                (string)$sent,
                _Tn(
                    singular: '%1$s member has been told by email about the new dates or place.',
                    plural: '%1$s members have been told by email about the new dates or place.',
                    count: $sent,
                    domain: 'events'
                )
            );
        }
        return $successes;
    }

    /**
     * Create the activity typed in event form, and have it attached to the event
     *
     * An active activity that has the same name is attached instead.
     *
     * @param array<string,mixed> $post   Posted values
     * @param array<string>       $errors Error messages
     *
     * @return array<string,mixed> Values to attach the activity
     */
    private function createActivity(array $post, array &$errors): array
    {
        $name = trim(mb_substr(trim((string)($post['new_activity'] ?? '')), 0, Activity::NAME_LENGTH));
        unset($post['create_activity'], $post['new_activity'], $post['attach_activity']);
        $post['add_activity'] = '1';
        if ($name === '' || !$this->accessControl->can('events:activities')) {
            return $post;
        }

        $id = $this->factory->make(Activities::class)->findActive($name);
        if ($id === null) {
            $activity = $this->factory->make(Activity::class);
            if (!$activity->check(['name' => $name, 'active' => '1'])) {
                return $post;
            }
            $successes = [];
            $this->storeEntity(
                entity: $activity,
                added: '',
                modified: '',
                failed: _T("An error occurred while storing the activity.", "events"),
                successes: $successes,
                errors: $errors
            );
            $id = $activity->getId();
        }
        $post['attach_activity'] = (string)$id;
        return $post;
    }

    /**
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('events_events');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'events_do_remove_event',
            $args
        );
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => (int)$args['id']]);
        } catch (NotFoundException) {
            return $this->getNotFoundMessage((int)$args['id']);
        }
        return sprintf(
            //TRANS: %1$s is the event name
            _T('Remove event \'%1$s\'', 'events'),
            $event->getName()
        );
    }

    /**
     * Remove object
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $event = $this->factory->make(Event::class, ['args' => (int)$post['id']]);
        //bookings are removed along with the event
        $bookings = $this->factory->make(Bookings::class)->getEventBookings($event);
        $event->remove();
        $this->notifier->notifyAll(Notifier::TEXT_EVENT_REMOVED, $bookings);
        return true;
    }

    // /CRUD - Delete
    // /CRUD
}
