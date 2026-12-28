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
use GaletteEvents\Api\EventNormalizer;
use GaletteEvents\Event;
use GaletteEvents\NotFoundException;
use GaletteEvents\Repository\Bookings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * An event, with the activities it offers
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GetEvent extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Login           $login      Login of the token owner
     * @param ObjectFactory   $factory    Objects factory
     * @param EventNormalizer $normalizer Events normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly ObjectFactory $factory,
        private readonly EventNormalizer $normalizer
    ) {
    }

    /**
     * Get an event
     *
     * One that cannot be displayed is not found either, so that identifiers
     * cannot be probed.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     * @param int      $id       Event identifier
     */
    #[Route(name: 'api.events.event', pattern: '/events/{id:' . self::ID_PATTERN . '}', methods: ['GET'])]
    public function __invoke(Request $request, Response $response, int $id): Response
    {
        try {
            $event = $this->factory->make(Event::class, ['args' => $id]);
        } catch (NotFoundException) {
            return $this->problem($response, 404, 'Event not found.');
        }
        if (!$event->canShow($this->login)) {
            return $this->problem($response, 404, 'Event not found.');
        }

        $member = (int)$this->login->id;
        $bookings = $member > 0
            ? $this->factory->make(Bookings::class)->getMemberSelections($member, [$id])
            : [];

        return $this->json(
            $response,
            [
                'data' => $this->normalizer->normalize(
                    event: $event,
                    people: $event->countPeople(),
                    booking: $bookings[$id] ?? null,
                    activities: true
                )
            ]
        );
    }
}
