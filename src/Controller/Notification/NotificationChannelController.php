<?php

declare(strict_types=1);

namespace App\Controller\Notification;

use App\DTO\Input\Notification\NotificationChannelInput;
use App\DTO\Output\Notification\ChannelTestResultApi;
use App\DTO\Output\Notification\NotificationChannelApi;
use App\DTO\Output\Notification\NotificationEventApi;
use App\Entity\Notification\NotificationChannel;
use App\Entity\User\User;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use App\Repository\Notification\NotificationChannelRepository;
use App\Service\Notification\ChannelConfigs;
use App\Service\Notification\ChannelSenders;
use App\Service\Notification\NotificationChannelEditor;
use App\Service\Platform\PlatformSettingsProvider;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfonycasts\MicroMapper\MicroMapperInterface;

/**
 * The places notifications are sent to besides the dashboard, and which kinds
 * each one takes. Tokens and webhook addresses go in and are never given back.
 */
#[IsGranted(User::ROLE)]
final class NotificationChannelController extends AbstractController
{
    public function __construct(
        private readonly NotificationChannelRepository $channels,
        private readonly NotificationChannelEditor $editor,
        private readonly ChannelSenders $senders,
        private readonly PlatformSettingsProvider $settings,
        private readonly MicroMapperInterface $microMapper,
    ) {}

    #[OA\Get(summary: 'Lists the kinds of notification, and whether a channel can take each.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The kinds.', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: new Model(type: NotificationEventApi::class))))]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/platform/notifications/events', name: 'app_notification_event_list', methods: [Request::METHOD_GET])]
    public function events(): JsonResponse
    {
        return new JsonResponse(array_map(
            static fn (NotificationEvent $event): NotificationEventApi => new NotificationEventApi($event->value, $event->label(), $event->description(), $event->isRoutable()),
            NotificationEvent::cases(),
        ));
    }

    #[OA\Get(summary: 'Lists the notification channels.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The channels.', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: new Model(type: NotificationChannelApi::class))))]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/platform/notifications/channels', name: 'app_notification_channel_list', methods: [Request::METHOD_GET])]
    public function list(): JsonResponse
    {
        return new JsonResponse($this->microMapper->mapMultiple($this->channels->findAllInOrder(), NotificationChannelApi::class));
    }

    #[OA\Post(summary: 'Adds a notification channel.', security: [['Bearer' => []]])]
    #[OA\Response(response: 201, description: 'The channel.', content: new Model(type: NotificationChannelApi::class))]
    #[OA\Response(response: 409, description: 'The channel has settings to encrypt, and APP_ENCRYPTION_KEY is not set.')]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/platform/notifications/channels', name: 'app_notification_channel_create', methods: [Request::METHOD_POST])]
    public function create(
        #[MapRequestPayload(validationGroups: ['Default', NotificationChannelInput::CREATE])]
        NotificationChannelInput $input,
    ): JsonResponse {
        $this->assertCanStore(NotificationChannelType::from((string) $input->type), $input);

        try {
            $channel = $this->editor->create($input);
        } catch (\InvalidArgumentException $e) {
            return self::invalid($e->getMessage());
        }

        $this->channels->save($channel);

        return new JsonResponse($this->microMapper->map($channel, NotificationChannelApi::class), Response::HTTP_CREATED);
    }

    #[OA\Patch(summary: 'Changes a notification channel. A field left out stays as it is.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The channel.', content: new Model(type: NotificationChannelApi::class))]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/platform/notifications/channels/{channel}', name: 'app_notification_channel_update', methods: [Request::METHOD_PATCH])]
    public function update(
        NotificationChannel $channel,
        #[MapRequestPayload]
        NotificationChannelInput $input,
    ): JsonResponse {
        $this->assertCanStore($channel->getType(), $input);

        try {
            $this->editor->update($channel, $input);
        } catch (\InvalidArgumentException $e) {
            return self::invalid($e->getMessage());
        }

        $this->channels->save($channel);

        return new JsonResponse($this->microMapper->map($channel, NotificationChannelApi::class));
    }

    #[OA\Delete(summary: 'Removes a notification channel. Notifications already sent stay on the dashboard.', security: [['Bearer' => []]])]
    #[OA\Response(response: 204, description: 'Removed.')]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/platform/notifications/channels/{channel}', name: 'app_notification_channel_delete', methods: [Request::METHOD_DELETE])]
    public function delete(NotificationChannel $channel): Response
    {
        $this->channels->delete($channel);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[OA\Post(summary: 'Sends a test notification to the channel right away.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'Whether it worked, and why not.', content: new Model(type: ChannelTestResultApi::class))]
    #[OA\Tag(name: 'Notifications')]
    #[Route('/v1/platform/notifications/channels/{channel}/test', name: 'app_notification_channel_test', methods: [Request::METHOD_POST])]
    public function test(NotificationChannel $channel): JsonResponse
    {
        $error = $this->senders->test($channel);

        return new JsonResponse(new ChannelTestResultApi(null === $error, $error));
    }

    /**
     * Channel settings are encrypted, so a channel that has any waits for the
     * key. An email channel to the account's own address needs none.
     */
    private function assertCanStore(NotificationChannelType $type, NotificationChannelInput $input): void
    {
        if (!$this->settings->isLegacyMode()) {
            return;
        }

        $hasSettings = array_any($input->config ?? [], static fn (mixed $value): bool => is_string($value) && '' !== trim($value));
        if (ChannelConfigs::needsEncryption($type) || $hasSettings) {
            throw new ConflictHttpException('Channel settings need APP_ENCRYPTION_KEY, which the installer generates.');
        }
    }

    /**
     * In the shape of every other refused change.
     */
    private static function invalid(string $message): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'code' => Response::HTTP_UNPROCESSABLE_ENTITY,
                'details' => [['field' => '', 'message' => $message]],
                'message' => 'Validation error',
            ],
            'success' => false,
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
