<?php

/**
 * This file is part of Galette Events plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2018-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteEvents;

use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;

/**
 * Plugin preferences, stored along with core ones
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class EventsPreferences
{
    private const string PREFIX = 'pref_events_';

    /** Send emails to members about their bookings */
    public const string NOTIFY_MEMBERS = self::PREFIX . 'notify_members';
    /** Days before an event its attendees are reminded; 0 not to remind them */
    public const string REMINDER_DAYS = self::PREFIX . 'reminder_days';

    /**
     * Constructor
     *
     * @param Preferences $preferences Core preferences
     */
    public function __construct(private Preferences $preferences)
    {
    }

    /**
     * Get the preferences the plugin declares
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getSchema(): array
    {
        return [
            self::NOTIFY_MEMBERS => [
                'type'      => PreferencesSchema::TYPE_BOOL,
                'default'   => true,
            ],
            self::REMINDER_DAYS => [
                'type'      => PreferencesSchema::TYPE_INT,
                'default'   => 2,
                'min'       => 0,
                'error'     => PreferencesSchema::ERR_POSITIVE_NUMBER,
            ],
        ];
    }

    /**
     * Are emails sent to members?
     */
    public function notifiesMembers(): bool
    {
        return (bool)$this->preferences->getPluginValue(self::NOTIFY_MEMBERS);
    }

    /**
     * Get the number of days before an event its attendees are reminded, 0 when they are not
     */
    public function getReminderDays(): int
    {
        return (int)$this->preferences->getPluginValue(self::REMINDER_DAYS);
    }
}
