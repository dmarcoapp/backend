<?php

declare(strict_types=1);

namespace App\DTO\Output\Notification;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * What the dashboard header needs on every page: how many are unseen, and
 * the account security notifications still waiting for a confirmation.
 */
final readonly class NotificationSummaryApi
{
    /**
     * @param list<NotificationApi> $unacknowledged
     */
    public function __construct(
        public int $unseen,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: NotificationApi::class)))]
        public array $unacknowledged,
    ) {}
}
