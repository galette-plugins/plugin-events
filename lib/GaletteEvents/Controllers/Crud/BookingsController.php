<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\Crud;

use Galette\Controllers\Attributes\Route;
use Analog\Analog;
use Galette\Entity\Adherent;
use Galette\Repository\Groups;
use Galette\Repository\Members;
use Galette\Repository\PaymentTypes;
use Galette\Core\Logs;
use Galette\Core\Pagination;
use Galette\Filters\MembersList;
use GaletteEvents\Filters\BookingsList;
use GaletteEvents\Booking;
use GaletteEvents\Controllers\PdfController;
use GaletteEvents\Event;
use GaletteEvents\NotFoundException;
use GaletteEvents\Notifier;
use GaletteEvents\Repository\Bookings;
use GaletteEvents\Repository\Events;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Throwable;

/**
 * Bookings controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @extends AbstractController<BookingsList>
 */

#[Route(
    name: 'events_remove_booking',
    pattern: '/booking/remove/{id:\d+}',
    handler: 'confirmDelete'
)]
#[Route(
    name: 'events_do_remove_booking',
    pattern: '/booking/remove[/{id:\d+}]',
    methods: 'POST',
    handler: 'delete'
)]
class BookingsController extends AbstractController
{
    /** @var list<string> Batch actions, as posted by the bookings list */
    private const array BATCH_ACTIONS = ['mailing', 'csv', 'csvbooking', 'labels', 'attendance', 'payment'];

    /** Session key of the bookings selected to be marked as paid */
    private const string PAYMENT_VAR = 'plugin-events-payment';

    /**
     * Entity name, for session keys and logs
     */
    protected function getEntityName(): string
    {
        return 'booking';
    }

    /**
     * List name, for filters session key
     */
    protected function getListName(): string
    {
        return 'bookings';
    }

    /**
     * Create empty list filters
     */
    protected function createFilters(): Pagination
    {
        return new BookingsList($this->preferences);
    }

    /**
     * Get the message for a booking that does not exist
     *
     * @param int $id Requested booking identifier
     */
    protected function getNotFoundMessage(int $id): string
    {
        return sprintf(
            //TRANS: %1$s is the booking identifier
            _T('No booking #%1$s.', 'events'),
            $id
        );
    }

    // CRUD - Create

    /**
     * Add page
     *
     * @param int|null $id_adh Booking id
     */
    #[Route(
        name: 'events_booking_add',
        pattern: '/booking/add[/{id_adh:\d+}]'
    )]
    public function add(Request $request, Response $response, ?int $id_adh = null): Response
    {
        return $this->edit(request: $request, response: $response, id: null, action: 'add', id_adh: $id_adh);
    }

    /**
     * Add action
     */
    #[Route(
        name: 'events_storebooking_add',
        pattern: '/booking/add',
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
     * @param string|null     $option One of 'page', 'order' or 'clear_filter'
     * @param string|int|null $value  Value of the option
     * @param string|int      $event  Linked event. May be an event ID, 'all' or 'guess'.
     */
    #[Route(
        name: 'events_bookings',
        pattern: '/bookings/{event:guess|all|\d+}[/{option:page|order|clear_filter}/{value:\d+}]'
    )]
    public function list(
        Request $request,
        Response $response,
        ?string $option = null,
        string|int|null $value = null,
        string|int $event = 'all'
    ): Response {
        $filters = $this->getFilters($option, $value);
        $linked_event = $event == 'guess' ? ($filters->event_filter ?? 'all') : $event;

        $event = null;
        if ($linked_event !== 'all') {
            try {
                $event = $this->factory->make(Event::class, ['args' => (int)$linked_event]);
            } catch (NotFoundException) {
                //event may have been removed since it has been filtered
                $filters->event_filter = null;
                $this->storeFilters($filters);
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [sprintf(
                        //TRANS: %1$s is the event identifier
                        _T('No event #%1$s.', 'events'),
                        (int)$linked_event
                    )],
                    redirect_url: $this->routeparser->urlFor('events_bookings', ['event' => 'all'])
                );
            }
            $filters->event_filter = (int)$linked_event;
        } else {
            $filters->event_filter = null;
        }

        //Groups
        $groups = $this->factory->make(Groups::class);
        $groups_list = $groups->getList();

        $bookings = $this->factory->make(Bookings::class, ['filters' => $filters]);
        $list = $bookings->getList();
        $events = $this->factory->make(Events::class);

        return $this->renderList(
            response: $response,
            template: 'bookings',
            filters: $filters,
            params: [
                'page_title'        => _T("Bookings management", "events"),
                'bookings'          => $bookings,
                'bookings_list'     => $list,
                'nb_bookings'       => $bookings->getCount(),
                'event'             => $event,
                'eventid'           => $linked_event,
                'events'            => $events->getList(full: true),
                'groups'            => $groups_list
            ]
        );
    }

    /**
     * Filtering; list shows the filtered event
     */
    #[Route(
        name: 'filter-bookingslist',
        pattern: '/bookings/filter/{event:guess|all|\d+}',
        methods: 'POST'
    )]
    public function filter(Request $request, Response $response): Response
    {
        $filters = $this->updateFilters($request);
        return $response
            ->withStatus(301)
            ->withHeader(
                'Location',
                $this->routeparser->urlFor('events_bookings', ['event' => (string)($filters->event_filter ?? 'all')])
            );
    }

    /**
     * Apply posted bookings filters
     *
     * @param BookingsList        $filters Filters
     * @param array<string,mixed> $post    Posted values
     */
    protected function applyPostedFilters(Pagination $filters, array $post): void
    {
        foreach (['paid_filter', 'payment_type_filter', 'event_filter', 'group_filter', 'member_group_filter'] as $name) {
            if (isset($post[$name])) {
                $filters->$name = $post[$name];
            }
        }
    }

    /**
     * Batch actions handler
     */
    #[Route(
        name: 'batch-eventslist',
        pattern: '/bookings/batch',
        methods: 'POST'
    )]
    public function handleBatch(Request $request, Response $response): Response
    {
        $post = (array)$request->getParsedBody();
        //bookings list, as it was displayed
        $list_url = $this->routeparser->urlFor('events_bookings', ['event' => 'guess']);

        $action = array_values(array_intersect(self::BATCH_ACTIONS, array_keys($post)))[0] ?? null;
        if ($action !== null && !$this->canBatch($action)) {
            Analog::log(
                'Logged in member ' . $this->login->login
                . ' has tried to run "' . $action . '" batch action on bookings'
                . ' without the right to do so.',
                Analog::WARNING
            );
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('events_bookings', ['event' => 'all'])
            );
        }

        $filters = clone $this->getFilters();
        $filters->selected = $post['entries_sel'] ?? [];

        //selection is restricted to bookings current logged-in user can list
        $bookings = $filters->selected === []
            ? []
            : $this->factory->make(Bookings::class, ['filters' => $filters])->getList();

        if (count($bookings) === 0 || $action === null) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [
                    count($bookings) === 0
                        ? _T("No booking was selected, please check at least one.", "events")
                        : _T("No action was matching.", "events")
                ],
                redirect_url: $list_url
            );
        }

        return $this->runBatch(response: $response, action: $action, filters: $filters, bookings: $bookings);
    }

    /**
     * Run a batch action: selection is stored in session, for the page that handles it
     *
     * @param Response       $response PSR Response
     * @param string         $action   Batch action
     * @param BookingsList   $filters  Filters, with selected bookings
     * @param array<Booking> $bookings Selected bookings current logged-in user can list
     */
    private function runBatch(Response $response, string $action, BookingsList $filters, array $bookings): Response
    {
        $members = new MembersList($this->preferences);
        $members->selected = array_map(fn(Booking $booking): ?int => $booking->getMemberId(), $bookings);

        if ($action === 'mailing') {
            $this->session->members_sendmail_filter = $members;
            $this->session->redirect_mailing = $this->routeparser->urlFor(
                'events_bookings',
                ['event' => (string)($filters->event_filter ?? 'all')]
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('mailing') . '?mailing_new=true');
        }

        if ($action === 'payment') {
            //selected bookings that no longer match list filters once paid by someone else have to be reported
            $filters->event_filter = null;
            $filters->paid_filter = Bookings::FILTER_DC_PAID;
            $filters->payment_type_filter = -1;
            $filters->group_filter = null;
            $filters->member_group_filter = null;
            $filters->selected = array_map(fn(Booking $booking): ?int => $booking->getId(), $bookings);
            $this->session->{self::PAYMENT_VAR} = $filters;
            return $response
                ->withStatus(303)
                ->withHeader('Location', $this->routeparser->urlFor('events_bookings_payment'));
        }

        [$session_var, $selection, $route] = match ($action) {
            'csv' => ['plugin-events-members', $members, 'csv-memberslist'],
            'csvbooking' => ['plugin-events-bookings', $filters, 'events_bookings_export'],
            'attendance' => [PdfController::SESSION_VAR, $filters, 'events_bookings_attendance'],
            'labels' => ['plugin-events-labels', $members, 'pdf-members-labels'],
            default => throw new \LogicException('Unknown batch action ' . $action)
        };
        $this->session->$session_var = $selection;
        return $response
            ->withStatus(307)
            ->withHeader('Location', $this->routeparser->urlFor($route) . '?session_var=' . $session_var);
    }

    /**
     * Bookings of current logged-in member
     */
    #[Route(
        name: 'events_my_bookings',
        pattern: '/bookings/mine'
    )]
    public function myBookings(Request $request, Response $response): Response
    {
        $this->view->render(
            $response,
            $this->getTemplate('my_bookings'),
            [
                'page_title'    => _T("My bookings", "events"),
                'bookings_list' => $this->login->id === null
                    ? []
                    : $this->factory->make(Bookings::class)->getMemberBookings($this->login->id)
            ]
        );
        return $response;
    }

    /**
     * Cancellation confirmation page, for the member who has booked
     *
     * @param int $id Booking ID
     */
    #[Route(
        name: 'events_cancel_booking',
        pattern: '/booking/cancel/{id:\d+}'
    )]
    public function confirmCancel(Request $request, Response $response, int $id): Response
    {
        $booking = $this->getCancellable($id);
        if ($booking === null) {
            return $this->redirectNotCancellable($response, $id);
        }

        $this->view->render(
            $response,
            'modals/confirm_removal.html.twig',
            [
                'mode'          => $request->getHeaderLine('X-Requested-With') === 'XMLHttpRequest' ? 'ajax' : '',
                'page_title'    => sprintf(
                    //TRANS: %1$s is the event name
                    _T('Cancel my booking on %1$s', 'events'),
                    $booking->getEvent()?->getName()
                ),
                'form_url'      => $this->routeparser->urlFor('events_do_cancel_booking', ['id' => (string)$id]),
                'cancel_uri'    => $this->routeparser->urlFor('events_my_bookings'),
                'approve_text'  => _T("Cancel my booking", "events"),
                'data'          => ['id' => $id]
            ]
        );
        return $response;
    }

    /**
     * Cancel a booking, for the member who has booked
     *
     * @param int $id Booking ID
     */
    #[Route(
        name: 'events_do_cancel_booking',
        pattern: '/booking/cancel/{id:\d+}',
        methods: 'POST'
    )]
    public function cancel(Request $request, Response $response, int $id): Response
    {
        $booking = $this->getCancellable($id);
        if ($booking === null || !$booking->cancel()) {
            return $this->redirectNotCancellable($response, $id);
        }
        $this->notifier->notify(Notifier::TEXT_CANCELLED, $booking);

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('events_my_bookings'),
            successes: [_T("Your booking has been cancelled.", "events")]
        );
    }

    /**
     * Get a booking current logged-in member can cancel
     *
     * @param int $id Booking ID
     */
    private function getCancellable(int $id): ?Booking
    {
        try {
            $booking = $this->factory->make(Booking::class, ['args' => $id]);
        } catch (NotFoundException) {
            return null;
        }
        return $booking->canCancel($this->login) ? $booking : null;
    }

    /**
     * Redirect when a booking cannot be cancelled
     *
     * Same answer for a missing booking, not to disclose the ones of other members.
     *
     * @param int $id Booking ID
     */
    private function redirectNotCancellable(Response $response, int $id): Response
    {
        Analog::log(
            'Member ' . $this->login->login . ' cannot cancel booking #' . $id . '.',
            Analog::INFO
        );
        return $this->redirectWithErrors(
            response: $response,
            errors: [_T("This booking cannot be cancelled: it is not yours, it has been paid, or event is closed.", "events")],
            redirect_url: $this->routeparser->urlFor('events_my_bookings')
        );
    }

    /**
     * Get an event current logged-in user can see
     *
     * Same answer for a missing event, not to disclose the others exist.
     *
     * @param int $id Event ID
     */
    private function getVisibleEvent(int $id): ?Event
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
        } catch (NotFoundException) {
            return null;
        }
        return $event->canShow($this->login) ? $event : null;
    }

    /**
     * Choose the event of a new booking, if current logged-in user can see it
     *
     * @param Booking $booking Booking
     * @param int     $id      Event ID
     */
    private function chooseEvent(Booking $booking, int $id): void
    {
        $event = $this->getVisibleEvent($id);
        if ($event !== null) {
            $booking->useEvent($event);
        }
    }

    /**
     * Activities of an event, to update the booking form
     *
     * @param int $id Event ID
     */
    #[Route(
        name: 'ajax-events_booking_activities',
        pattern: '/ajax/booking/activities/{id:\d+}'
    )]
    public function activities(Request $request, Response $response, int $id): Response
    {
        $event = $this->getVisibleEvent($id);
        if ($event === null) {
            return $response->withStatus(404);
        }

        $booking = $this->factory->make(Booking::class)->useEvent($event);
        $this->view->render($response, $this->getTemplate('booking_activities'), ['booking' => $booking]);
        return $response;
    }

    /**
     * Amount of a booking, to update its form
     *
     * @param int $id Event ID
     */
    #[Route(
        name: 'ajax-events_booking_amount',
        pattern: '/ajax/booking/amount/{id:\d+}'
    )]
    public function amount(Request $request, Response $response, int $id): Response
    {
        $get = $request->getQueryParams();
        $booking = $this->factory->make(Booking::class);
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
            if (!empty($get['booking'])) {
                $booking->load((int)$get['booking']);
            }
        } catch (NotFoundException) {
            return $response->withStatus(404);
        }
        //same answer as a missing event or booking, not to disclose it exists
        if (!$event->canShow($this->login) || ($booking->getId() !== null && !$booking->canEdit($this->login))) {
            return $response->withStatus(404);
        }

        $booking->select(
            event: $event,
            people: max(1, (int)($get['people'] ?? 1)),
            checked: array_map(intval(...), array_values((array)($get['activities'] ?? [])))
        );
        $this->view->render($response, $this->getTemplate('booking_amount'), ['booking' => $booking]);
        return $response;
    }

    /**
     * Payment page of selected bookings
     */
    #[Route(
        name: 'events_bookings_payment',
        pattern: '/bookings/payment'
    )]
    public function payment(Request $request, Response $response): Response
    {
        $bookings = $this->getPaymentSelection();
        $payable = array_filter($bookings, fn(Booking $booking): bool => $booking->isPayable());
        if (count($payable) === 0) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [
                    count($bookings) === 0
                        ? _T("No booking was selected, please check at least one.", "events")
                        : _T("Selected bookings are already paid, or have no amount.", "events")
                ],
                redirect_url: $this->routeparser->urlFor('events_bookings', ['event' => 'guess'])
            );
        }

        $this->view->render(
            $response,
            $this->getTemplate('bookings_payment'),
            [
                'page_title'    => _T("Mark bookings as paid", "events"),
                'payable'       => $payable,
                'skipped'       => array_filter($bookings, fn(Booking $booking): bool => !$booking->isPayable()),
                'total'         => array_sum(array_map(fn(Booking $booking): float => (float)$booking->getAmount(), $payable))
            ]
        );
        return $response;
    }

    /**
     * Mark selected bookings as paid
     */
    #[Route(
        name: 'events_do_bookings_payment',
        pattern: '/bookings/payment',
        methods: 'POST'
    )]
    public function doPayment(Request $request, Response $response): Response
    {
        $post = (array)$request->getParsedBody();
        $method = (int)($post['payment_method'] ?? 0);
        if (!array_key_exists($method, $this->factory->make(PaymentTypes::class)->getList())) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Please select a payment type.", "events")],
                redirect_url: $this->routeparser->urlFor('events_bookings_payment')
            );
        }

        //bookings may have changed since the page was displayed: only those shown, with the same amount, are paid
        $shown = array_map(floatval(...), (array)($post['amounts'] ?? []));
        $bookings = $this->getPaymentSelection();
        $payable = array_filter(
            $bookings,
            fn(Booking $booking): bool => $booking->isPayable()
                && isset($shown[$booking->getId()])
                && abs($shown[$booking->getId()] - (float)$booking->getAmount()) < 0.001
        );
        $list_url = $this->routeparser->urlFor('events_bookings', ['event' => 'guess']);

        try {
            $paid = count($this->factory->make(Bookings::class)->markPaid($payable, $method));
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to mark bookings as paid', Analog::ERROR);
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("An error occurred, no booking has been marked as paid.", "events")],
                redirect_url: $list_url
            );
        }
        unset($this->session->{self::PAYMENT_VAR});

        $skipped = count($bookings) - $paid;
        return $this->redirect(
            response: $response,
            redirect_url: $list_url,
            successes: $paid === 0 ? [] : [
                str_replace(
                    '%1$s',
                    (string)$paid,
                    _Tn(
                        singular: '%1$s booking has been marked as paid.',
                        plural: '%1$s bookings have been marked as paid.',
                        count: $paid,
                        domain: 'events'
                    )
                )
            ],
            warnings: $skipped === 0 ? [] : [
                str_replace(
                    '%1$s',
                    (string)$skipped,
                    _Tn(
                        singular: '%1$s booking has been skipped: already paid, without amount, or changed in the meantime.',
                        plural: '%1$s bookings have been skipped: already paid, without amount, or changed in the meantime.',
                        count: $skipped,
                        domain: 'events'
                    )
                )
            ],
            errors: $bookings === [] ? [_T("No booking was selected, please check at least one.", "events")] : []
        );
    }

    /**
     * Get bookings selected to be marked as paid, among the ones current logged-in user can list
     *
     * @return array<Booking>
     */
    private function getPaymentSelection(): array
    {
        $filters = $this->session->{self::PAYMENT_VAR} ?? null;
        if (!$filters instanceof BookingsList || $filters->selected === []) {
            return [];
        }
        return $this->factory->make(Bookings::class, ['filters' => $filters])->getList(full: true);
    }

    /**
     * Can current logged-in user run a batch action on bookings
     *
     * Mailings, exports and labels follow Galette permissions on members.
     *
     * @param string $action Batch action
     */
    private function canBatch(string $action): bool
    {
        return $this->accessControl->can(match ($action) {
            'mailing' => 'mailing:send',
            'labels', 'attendance' => 'member:print',
            'payment' => 'events:payments',
            default => 'member:export'
        });
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int|null $id     Model id
     * @param string   $action Action
     * @param int|null $id_adh Member ID (for add)
     */
    #[Route(
        name: 'events_booking_edit',
        pattern: '/booking/edit/{id:\d+}'
    )]
    public function edit(Request $request, Response $response, ?int $id = null, string $action = 'edit', ?int $id_adh = null): Response
    {
        $get = $request->getQueryParams();
        $route_params = [];

        $booking = $this->factory->make(Booking::class);

        if ($id !== null) {
            try {
                $booking->load($id);
            } catch (NotFoundException) {
                return $this->redirectNotFound($response, $id);
            }
        }

        if ($booking->getId() !== null && !$booking->canEdit($this->login)) {
            return $this->redirectForbidden($response, $booking->getId());
        }

        //values posted before an error, or before the event has been changed
        $values = $this->pullFormValues($this->getFormName($booking->getId()));
        if ($values !== null) {
            $booking->check($values);
        }

        // template variable declaration
        $title = $booking->getId() !== null
            ? sprintf('%1$s - %2$s', _T("Booking", "events"), $booking->getMember()->sname)
            : _T("New booking", "events");

        //Events
        $events = $this->factory->make(Events::class);
        //staff members book for anyone, group managers for members of the groups they manage
        $books_others = $this->accessControl->can('events:bookings');
        if ($action === 'add') {
            if (isset($get['event'])) {
                $this->chooseEvent($booking, (int)$get['event']);
            }
            if ($id_adh !== null && $books_others) {
                $booking->setMember($id_adh);
            } elseif (!$this->login->isSuperAdmin() && !$books_others) {
                $booking->setMember($this->login->id);
            }
        }

        if ($books_others) {
            // members
            $m = $this->factory->make(Members::class);
            $members = $m->getDropdownMembers();

            $route_params['members'] = [
                'filters'   => $m->getFilters(),
                'count'     => $m->getCount()
            ];

            //check if current attached member is part of the list
            if (
                $booking->getMemberId() > 0
                && !isset($members[$booking->getMemberId()])
            ) {
                $members[$booking->getMemberId()] = Adherent::getSName($this->zdb, $booking->getMemberId(), wid: true);
            }

            if (count($members)) {
                $route_params['members']['list'] = $members;
            }
        } else {
            $booking->setMember($this->login->id);
        }

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('booking'),
            array_merge(
                $route_params,
                [
                    'page_title'        => $title,
                    'booking'           => $booking,
                    'events'            => $events->getList(bookable: true),
                    'require_dialog'    => true,
                    'require_calendar'  => true,
                    // pseudo random int
                    'time'              => time()
                ]
            )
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
        name: 'events_storebooking_edit',
        pattern: '/booking/edit/{id:\d+}',
        methods: 'POST'
    )]
    public function doEdit(Request $request, Response $response, ?int $id = null, string $action = 'edit'): Response
    {
        $post = $request->getParsedBody();
        $booking = $this->factory->make(Booking::class);
        if (!empty($post['id'])) {
            try {
                $booking->load((int)$post['id']);
            } catch (NotFoundException) {
                return $this->redirectNotFound($response, (int)$post['id']);
            }
        }

        if ($booking->getId() !== null && !$booking->canEdit($this->login)) {
            return $this->redirectForbidden($response, $booking->getId());
        }

        if (isset($post['cancel'])) {
            $redirect_url = $this->routeparser->urlFor(
                'events_bookings',
                ['event' => 'guess']
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $redirect_url);
        }

        $success_detected = [];
        $error_detected = [];
        $goto_list = true;

        $former = clone $booking;
        // Validation
        if (!$booking->check($post)) {
            $error_detected = array_merge($error_detected, $booking->getErrors());
        }

        if (count($error_detected) == 0 && isset($post['save'])) {
            $this->storeEntity(
                entity: $booking,
                added: _T("New booking has been successfully added.", "events"),
                modified: _T("Booking has been modified.", "events"),
                failed: _T("An error occurred while storing the booking.", "events"),
                successes: $success_detected,
                errors: $error_detected
            );
        }

        $this->notifyMember($booking, $former, $success_detected);
        $warning_detected = $this->getCapacityWarnings($booking, $success_detected);
        if (!isset($post['save'])) {
            $error_detected = [];
            $goto_list = false;
            $warning_detected = [_T('Do not forget to store the booking', 'events')];
        }

        if (count($error_detected) == 0 && $goto_list) {
            $redirect_url = $this->routeparser->urlFor(
                'events_bookings',
                ['event' => (string)$booking->getEventId()]
            );
        } else {
            $this->keepFormValues($this->getFormName($booking->getId()), $post);
            $redirect_url = $booking->getId() !== null
                ? $this->routeparser->urlFor('events_booking_edit', ['id' => (string)$booking->getId(), 'action' => 'edit'])
                : $this->routeparser->urlFor('events_booking_add', ['action' => 'add']);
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
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('events_bookings', ['event' => 'all'] + $args);
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'events_do_remove_booking',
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
            $booking = $this->factory->make(Booking::class, ['args' => (int)$args['id']]);
        } catch (NotFoundException) {
            return $this->getNotFoundMessage((int)$args['id']);
        }
        $member = $booking->getMember();
        $event = $booking->getEvent();
        return sprintf(
            //TRANS: %1$s is the member name, %2$s the event name.
            _T('Remove booking for %1$s on %2$s', 'events'),
            $member->sname,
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
        $booking = $this->factory->make(Booking::class, ['args' => (int)$post['id']]);
        $booking->remove();
        $this->notifier->notify(Notifier::TEXT_CANCELLED, $booking);
        return true;
    }

    // /CRUD - Delete
    // /CRUD

    /**
     * Tell the member about a booking that has been stored; comments and payments are not worth an email
     *
     * @param Booking      $booking   Booking
     * @param Booking      $former    Booking before it has been changed, without id for a new one
     * @param list<string> $successes Success messages, none if booking has not been stored
     */
    private function notifyMember(Booking $booking, Booking $former, array $successes): void
    {
        if ($successes === []) {
            return;
        }
        if ($former->getId() !== null && $former->getMemberId() !== $booking->getMemberId()) {
            //booking has been given to someone else
            $this->notifier->notify(Notifier::TEXT_CANCELLED, $former);
            $this->notifier->notify(Notifier::TEXT_BOOKED, $booking);
        } elseif ($former->getAnnounced() !== $booking->getAnnounced()) {
            $this->notifier->notify($former->getId() === null ? Notifier::TEXT_BOOKED : Notifier::TEXT_CHANGED, $booking);
        }
    }

    /**
     * Warn those who manage bookings when the stored one exceeds the capacity of its event
     *
     * @param Booking      $booking   Booking
     * @param list<string> $successes Success messages, none if booking has not been stored
     *
     * @return list<string>
     */
    private function getCapacityWarnings(Booking $booking, array $successes): array
    {
        if ($successes === [] || $booking->getEvent()?->isOverbooked() !== true) {
            return [];
        }
        return [_T("There are more attendees than the event allows.", "events")];
    }
}
