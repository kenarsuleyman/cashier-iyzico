<?php

namespace CashierIyzico;

/**
 * iyzico subscription statuses.
 *
 * @see .reference/iyzico-docs/tr/urunler/abonelik/abonelik-entegrasyonu/abonelik-islemleri.md
 */
final class SubscriptionStatus
{
    /** Active and being charged regularly (also during a plan trial). */
    public const ACTIVE = 'ACTIVE';

    /** Started as pending (not charging) or stopped. Can be activated. */
    public const PENDING = 'PENDING';

    /** A recurring payment failed. Can be retried for up to 160 days. */
    public const UNPAID = 'UNPAID';

    /** Replaced by a new subscription after a plan upgrade. */
    public const UPGRADED = 'UPGRADED';

    public const CANCELED = 'CANCELED';

    /** The plan's recurrence count was reached. No further charges. */
    public const EXPIRED = 'EXPIRED';

    /**
     * Statuses after which iyzico will never charge the subscription again.
     */
    public const TERMINAL = [self::CANCELED, self::EXPIRED, self::UPGRADED];
}
