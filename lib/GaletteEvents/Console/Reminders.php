<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents\Console;

use DI\Attribute\Inject;
use Galette\Console\Command\AbstractCommand;
use Galette\Core\Preferences;
use GaletteEvents\EventsPreferences;
use GaletteEvents\Notifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Remind members of the events they booked, to run once a day
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'events:reminders',
    description: 'Remind members of the events they booked'
)]
class Reminders extends AbstractCommand
{
    #[Inject]
    protected Preferences $preferences;

    #[Inject]
    protected EventsPreferences $eventsprefs;

    #[Inject]
    protected Notifier $notifier;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->notifier->isEnabled() || $this->eventsprefs->getReminderDays() === 0) {
            $this->io->note('Events reminders, or emailing, are disabled: nothing was sent.');
            return Command::SUCCESS;
        }

        //emails link to the event page: a command line has no request to guess the address from
        if (empty($this->preferences->getConfigValue('pref_galette_url'))) {
            $this->io->error(
                _T('Please set your instance URL from the advanced configuration, or define the "GALETTE_URI" constant.')
            );
            return Command::FAILURE;
        }

        $this->io->success(sprintf('Events reminders sent: %d.', $this->notifier->sendReminders()));
        return Command::SUCCESS;
    }
}
