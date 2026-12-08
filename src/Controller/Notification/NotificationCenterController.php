<?php

declare(strict_types=1);

namespace App\Controller\Notification;

use App\DTO\Input\Common\Pagination;
use App\DTO\Input\Notification\SeenUpTo;
use App\DTO\Output\Common\PaginationApi;
use App\DTO\Output\Common\PaginationMetaApi;
use App\DTO\Output\Notification\NotificationApi;
use App\DTO\Output\Notification\NotificationSummaryApi;
use App\Entity\Notification\Notification;
use App\Entity\User\User;
use App\Repository\Notification\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfonycasts\MicroMapper\MicroMapperInterface;

/**
 * Every notification DMARCo kept, whatever the channels did with it, so an
 * installation without outgoing mail still learns about a strange sign-in.
 */
#[IsGranted(User::ROLE)]
final class NotificationCenterController extends AbstractController
{
    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly EntityManagerInterface $entityManager,
        private readonly MicroMapperInterface $microMapper,
    ) {}

    #[OA\Get(
        description: 'Newest first. Filter with filter[eq:event]=weekly_overview, filter[eq:severity]=warning, or unseen=1 for the unseen ones only.',
        summary: 'Lists the notifications, paginated.',
        security: [['Bearer' => []]],
    )]
    #[OA\Parameter(name: 'unseen', in: 'query', required: false, schema: new OA\Schema(type: 'boolean'))]
    #[OA\Response(
        response: 200,
        description: 'Paginated list of notifications.',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: NotificationApi::class))),
                new OA\Property(property: 'meta', ref: new Model(type: PaginationMetaApi::class)),
            ],
            type: 'object',
        ),
    )]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/notifications', name: 'app_notification_list', methods: [Request::METHOD_GET])]
    public function list(
        Request $request,
        #[MapQueryString]
        ?Pagination $pagination = null,
    ): JsonResponse {
        $paginator = $this->notifications->getPaginated($pagination ?? new Pagination(), $request->query->getBoolean('unseen'));

        return new JsonResponse(new PaginationApi(
            items: $this->microMapper->mapMultiple($paginator, NotificationApi::class),
            meta: new PaginationMetaApi($paginator, Notification::class),
        ));
    }

    #[OA\Get(summary: 'How many notifications are unseen.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The summary.', content: new Model(type: NotificationSummaryApi::class))]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/notifications/summary', name: 'app_notification_summary', methods: [Request::METHOD_GET])]
    public function summary(): JsonResponse
    {
        return new JsonResponse(new NotificationSummaryApi($this->notifications->countUnseen()));
    }

    #[OA\Post(summary: 'Marks every notification up to and including the given one seen.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'How many were marked.', content: new OA\JsonContent(properties: [new OA\Property(property: 'marked', type: 'integer')], type: 'object'))]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/notifications/seen', name: 'app_notification_seen_all', methods: [Request::METHOD_POST])]
    public function seenUpTo(
        #[MapRequestPayload]
        SeenUpTo $input,
    ): JsonResponse {
        $last = $this->notifications->find($input->upTo);
        if (!$last instanceof Notification) {
            throw new NotFoundHttpException('No such notification.');
        }

        return new JsonResponse(['marked' => $this->notifications->markSeenUpTo($last, self::now())]);
    }

    #[OA\Post(summary: 'Marks a notification seen.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The notification.', content: new Model(type: NotificationApi::class))]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/notifications/{notification}/seen', name: 'app_notification_seen', methods: [Request::METHOD_POST])]
    public function seen(Notification $notification): JsonResponse
    {
        $notification->markSeen(self::now());
        $this->entityManager->flush();

        return new JsonResponse($this->microMapper->map($notification, NotificationApi::class));
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
