<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Controllers;

use DI\Attribute\Inject;
use Galette\Controllers\AbstractPluginController;
use Galette\Controllers\Attributes\Route;
use GaletteEvents\EventsPreferences;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Plugin preferences controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PreferencesController extends AbstractPluginController
{
    /**
     * @var array<string, mixed>
     */
    #[Inject("Plugin Galette Events")]
    protected array $module_info;

    #[Inject]
    protected EventsPreferences $eventsprefs;

    /**
     * Preferences page
     */
    #[Route(
        name: 'events_preferences',
        pattern: '/preferences'
    )]
    public function preferences(Request $request, Response $response): Response
    {
        $this->view->render(
            $response,
            $this->getTemplate('preferences'),
            [
                'page_title'        => _T("Events preferences", "events"),
                'notify_members'    => $this->eventsprefs->notifiesMembers(),
                'reminder_days'     => $this->eventsprefs->getReminderDays()
            ]
        );
        return $response;
    }

    /**
     * Store preferences
     */
    #[Route(
        name: 'events_store_preferences',
        pattern: '/preferences',
        methods: 'POST'
    )]
    public function store(Request $request, Response $response): Response
    {
        $post = (array)$request->getParsedBody();
        $stored = $this->preferences->setValues(
            [
                //an unchecked box is not posted
                EventsPreferences::NOTIFY_MEMBERS   => (int)isset($post['notify_members']),
                EventsPreferences::REMINDER_DAYS    => trim((string)($post['reminder_days'] ?? '0'))
            ],
            $this->login
        );

        if ($stored) {
            $this->flash->addMessage('success_detected', _T("Preferences have been stored.", "events"));
        } else {
            foreach ($this->preferences->getErrors() as $error) {
                $this->flash->addMessage('error_detected', $error);
            }
        }
        return $response
            ->withStatus(302)
            ->withHeader('Location', $this->routeparser->urlFor('events_preferences'));
    }
}
