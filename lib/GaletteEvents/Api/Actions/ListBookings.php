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
use GaletteEvents\Api\BookingNormalizer;
use GaletteEvents\Repository\Bookings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Bookings of the token owner, as on the "My bookings" page
 *
 * Those of other members are not sent to anyone, would they manage bookings.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListBookings extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Login             $login      Login of the token owner
     * @param ObjectFactory     $factory    Objects factory
     * @param BookingNormalizer $normalizer Bookings normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly ObjectFactory $factory,
        private readonly BookingNormalizer $normalizer
    ) {
    }

    /**
     * List bookings of the token owner, last events first
     *
     * Query parameters: page, per_page (up to 100).
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.events.bookings', pattern: '/bookings', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $pagination = $this->getPagination($request);
        if ($pagination === null) {
            return $this->invalidPagination($response);
        }
        [$page, $per_page] = $pagination;

        $member = (int)$this->login->id;
        $bookings = $this->factory->make(Bookings::class);
        $data = [];
        foreach ($bookings->getMemberBookings($member, limit: $per_page, offset: ($page - 1) * $per_page) as $booking) {
            $data[] = $this->normalizer->normalize($booking);
        }

        return $this->json(
            $response,
            [
                'data' => $data,
                'meta' => [
                    'total' => $bookings->countMemberBookings($member),
                    'page' => $page,
                    'per_page' => $per_page
                ]
            ]
        );
    }
}
