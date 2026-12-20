<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers\Crud;

use Galette\Controllers\Attributes\Route;
use Galette\Core\Pagination;
use GaletteEvents\Filters\ActivitiesList;
use GaletteEvents\Activity;
use GaletteEvents\Event;
use GaletteEvents\Filters\EventsList;
use GaletteEvents\NotFoundException;
use GaletteEvents\Repository\Events;
use GaletteEvents\Repository\Activities;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Activities controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @extends AbstractController<ActivitiesList>
 */

#[Route(
    name: 'filter-activitieslist',
    pattern: '/activities/filter',
    methods: 'POST',
    handler: 'filter'
)]
#[Route(
    name: 'events_remove_activity',
    pattern: '/activity/remove/{id:\d+}',
    handler: 'confirmDelete'
)]
#[Route(
    name: 'events_do_remove_activity',
    pattern: '/activity/remove[/{id:\d+}]',
    methods: 'POST',
    handler: 'delete'
)]
class ActivitiesController extends AbstractController
{
    /**
     * Entity name, for session keys and logs
     */
    protected function getEntityName(): string
    {
        return 'activity';
    }

    /**
     * List name, for filters session key
     */
    protected function getListName(): string
    {
        return 'activities';
    }

    /**
     * Create empty list filters
     */
    protected function createFilters(): Pagination
    {
        return new ActivitiesList($this->preferences);
    }

    /**
     * Get the message for an activity that does not exist
     *
     * @param int $id Requested activity identifier
     */
    protected function getNotFoundMessage(int $id): string
    {
        return sprintf(
            //TRANS: %1$s is the activity identifier
            _T('No activity #%1$s.', 'events'),
            $id
        );
    }

    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'events_activity_add',
        pattern: '/activity/add'
    )]
    public function add(Request $request, Response $response): Response
    {
        return $this->edit(request: $request, response: $response, id: null, action: 'add');
    }

    /**
     * Add action
     */
    #[Route(
        name: 'events_storeactivity_add',
        pattern: '/activity/add',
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
        name: 'events_activities',
        pattern: '/activities[/{option:page|order}/{value:\d+}]'
    )]
    public function list(Request $request, Response $response, ?string $option = null, string|int|null $value = null): Response
    {
        $filters = $this->getFilters($option, $value);
        $activities = $this->factory->make(Activities::class, ['filters' => $filters]);

        return $this->renderList(
            response: $response,
            template: 'activities',
            filters: $filters,
            params: [
                'page_title'            => _T("Activities management", "events"),
                'activities'            => $activities->getList(),
                'nb_activities'         => $activities->getCount(),
            ]
        );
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
        name: 'events_activity_edit',
        pattern: '/activity/edit/{id:\d+}'
    )]
    public function edit(Request $request, Response $response, ?int $id = null, string $action = 'edit'): Response
    {
        $activity = $this->factory->make(Activity::class);

        if ($id !== null) {
            try {
                $activity->load($id);
            } catch (NotFoundException) {
                return $this->redirectNotFound($response, $id);
            }
        }

        //values posted before an error
        $values = $this->pullFormValues($this->getFormName($activity->getId()));
        if ($values !== null) {
            $activity->check($values);
        }

        // template variable declaration
        $title = $activity->getId() !== null
            ? sprintf('%1$s - %2$s', _T("Activity", "events"), $activity->getName())
            : _T("New activity", "events");

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('activity'),
            [
                'page_title'    => $title,
                'activity'      => $activity,
                // pseudo random int
                'time'          => time()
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
        name: 'events_storeactivity_edit',
        pattern: '/activity/store',
        methods: 'POST'
    )]
    public function doEdit(Request $request, Response $response, ?int $id = null, string $action = 'edit'): Response
    {
        $post = $request->getParsedBody();
        $activity = $this->factory->make(Activity::class);
        if (!empty($post['id'])) {
            try {
                $activity->load((int)$post['id']);
            } catch (NotFoundException) {
                return $this->redirectNotFound($response, (int)$post['id']);
            }
        }

        $successes = [];
        $errors = [];
        if ($activity->check($post)) {
            $this->storeEntity(
                entity: $activity,
                added: _T("New activity has been successfully added.", "events"),
                modified: _T("Activity has been modified.", "events"),
                failed: _T("An error occurred while storing the activity.", "events"),
                successes: $successes,
                errors: $errors
            );
        } else {
            $errors = $activity->getErrors();
        }

        if (count($errors) === 0) {
            $redirect_url = $this->routeparser->urlFor('events_activities');
        } else {
            $this->keepFormValues($this->getFormName($activity->getId()), $post);
            $redirect_url = $activity->getId() !== null
                ? $this->routeparser->urlFor('events_activity_edit', ['id' => (string)$activity->getId()])
                : $this->routeparser->urlFor('events_activity_add');
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $successes,
            errors: $errors
        );
    }

    /**
     * Page to choose the event an activity is added to
     *
     * @param int $id Activity ID
     */
    #[Route(
        name: 'events_activity_attach',
        pattern: '/activity/{id:\d+}/attach'
    )]
    public function attach(Request $request, Response $response, int $id): Response
    {
        $activity = $this->getAttachable($id);
        if ($activity === null) {
            return $this->redirectNotAttachable($response, $id);
        }

        $this->view->render(
            $response,
            $this->getTemplate('activity_attach'),
            [
                'page_title'    => sprintf(
                    //TRANS: %1$s is the activity name
                    _T('Add %1$s to an event', 'events'),
                    $activity->getName()
                ),
                'activity'      => $activity,
                'events'        => $this->getTargetEvents($id)
            ]
        );
        return $response;
    }

    /**
     * Add an activity to an event
     *
     * @param int $id Activity ID
     */
    #[Route(
        name: 'events_do_activity_attach',
        pattern: '/activity/{id:\d+}/attach',
        methods: 'POST'
    )]
    public function doAttach(Request $request, Response $response, int $id): Response
    {
        $activity = $this->getAttachable($id);
        if ($activity === null) {
            return $this->redirectNotAttachable($response, $id);
        }

        $post = (array)$request->getParsedBody();
        $event = $this->getTargetEvents($id)[(int)($post['event'] ?? 0)] ?? null;
        if ($event === null) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Please choose an event from the list.", "events")],
                redirect_url: $this->routeparser->urlFor('events_activity_attach', ['id' => (string)$id])
            );
        }

        $successes = [];
        $errors = [];
        $this->storeEntity(
            entity: $event->attachActivity($activity, isset($post['required']) ? Activity::REQUIRED : Activity::YES),
            added: '',
            modified: _T("Activity has been attached to event.", "events"),
            failed: _T("An error occurred while storing the event.", "events"),
            successes: $successes,
            errors: $errors
        );
        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('events_activities'),
            successes: $successes,
            errors: $errors
        );
    }

    /**
     * Get an activity that can be added to an event
     *
     * @param int $id Activity ID
     */
    private function getAttachable(int $id): ?Activity
    {
        try {
            $activity = $this->factory->make(Activity::class, ['args' => $id]);
        } catch (NotFoundException) {
            return null;
        }
        return $activity->isActive() ? $activity : null;
    }

    /**
     * Redirect when an activity cannot be added to an event
     *
     * @param int $id Activity ID
     */
    private function redirectNotAttachable(Response $response, int $id): Response
    {
        return $this->redirectWithErrors(
            response: $response,
            errors: [_T("This activity does not exist, or is not active.", "events")],
            redirect_url: $this->redirectUri([])
        );
    }

    /**
     * Get events an activity can be added to: not over yet, and current logged-in user can edit them
     *
     * @param int $activity Activity ID
     *
     * @return array<int, Event>
     */
    private function getTargetEvents(int $activity): array
    {
        $filters = new EventsList($this->preferences);
        $filters->period_filter = Events::FILTER_UPCOMING;
        $events = [];
        foreach ($this->factory->make(Events::class, ['filters' => $filters])->getList(full: true) as $event) {
            if ($event instanceof Event && $event->canEdit($this->login) && !isset($event->getActivities()[$activity])) {
                $events[(int)$event->getId()] = $event;
            }
        }
        return $events;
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
        return $this->routeparser->urlFor('events_activities');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'events_do_remove_activity',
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
            $activity = $this->factory->make(Activity::class, ['args' => (int)$args['id']]);
        } catch (NotFoundException) {
            return $this->getNotFoundMessage((int)$args['id']);
        }
        return sprintf(
            //TRANS %1$s is activity name
            _T('Remove activity %1$s', 'events'),
            $activity->getName()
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
        $activity = $this->factory->make(Activity::class, ['args' => (int)$args['id']]);
        $activity->remove();
        return true;
    }

    // /CRUD - Delete
    // /CRUD
}
