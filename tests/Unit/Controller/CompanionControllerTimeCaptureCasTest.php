<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Controller;

use OCA\Ticketcheck\Controller\CompanionController;
use OCA\Ticketcheck\Db\TcTimeCaptures;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\CompanionGateService;
use OCA\Ticketcheck\Service\CompanionPushService;
use OCA\Ticketcheck\Service\CompanionTicketService;
use OCA\Ticketcheck\Service\IdempotencyService;
use OCA\Ticketcheck\Service\KnowledgeBaseService;
use OCA\Ticketcheck\Service\TimerStateMachine;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Bug 20261204-timecapture-cas-fail-open: book/correct/void without an
 * expectedUpdatedAt token are concurrency failures (409
 * capture_version_conflict), not generic 422 validation errors. The check must
 * run before the mutation is attempted and must not consume the idempotency
 * key.
 */
final class CompanionControllerTimeCaptureCasTest extends TestCase
{
	/**
	 * @param array<string,mixed> $params
	 * @return array{0: CompanionController, 1: TimerStateMachine&MockObject, 2: array<string,array<string,mixed>>}
	 */
	private function makeController(array $params): array
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $k, $default = null) => $params[$k] ?? $default
		);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$machine = $this->createMock(TimerStateMachine::class);
		$machine->method('mutationPayloadHash')->willReturn('payload-hash');

		$cache = [];
		$idempotency = $this->createMock(IdempotencyService::class);
		$idempotency->method('run')->willReturnCallback(
			static function (string $userId, string $scope, ?string $key, callable $op) use (&$cache): mixed {
				if ($key === null) {
					return $op();
				}
				$cacheKey = $userId . '|' . $scope . '|' . $key;
				if (!array_key_exists($cacheKey, $cache)) {
					$cache[$cacheKey] = $op();
				}
				return $cache[$cacheKey];
			}
		);

		return [
			new CompanionController(
				'ticketcheck',
				$request,
				$session,
				$this->createMock(CompanionGateService::class),
				$this->createMock(CompanionTicketService::class),
				$this->createMock(IConfig::class),
				$this->createMock(AttachmentUploadService::class),
				$this->createMock(AttachmentDeliveryService::class),
				$idempotency,
				$this->createMock(CompanionPushService::class),
				$this->createMock(KnowledgeBaseService::class),
				timeCaptures: $machine,
			),
			$machine,
			$cache,
		];
	}

	public function testBookWithoutCasReturns409AndNeverMutates(): void
	{
		[$ctrl, $machine, $cache] = $this->makeController([
			'clientMutationId' => 'companion-book-cas-01',
			'workDate' => '2026-12-04',
			'durationMinutes' => 30,
		]);
		$machine->expects($this->never())->method('bookCapture');

		$response = $ctrl->timeCaptureAction(77, 'book');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('capture_version_conflict', $response->getData()['error']['code']);
		$this->assertSame([], $cache, 'missing-CAS request must not burn the idempotency key');
	}

	public function testVoidWithoutCasReturns409AndNeverMutates(): void
	{
		[$ctrl, $machine, $cache] = $this->makeController([
			'clientMutationId' => 'companion-void-cas-01',
		]);
		$machine->expects($this->never())->method('voidCapture');

		$response = $ctrl->timeCaptureAction(77, 'void');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('capture_version_conflict', $response->getData()['error']['code']);
		$this->assertSame([], $cache);
	}

	public function testCorrectWithoutCasReturns409AndNeverMutates(): void
	{
		[$ctrl, $machine, $cache] = $this->makeController([
			'clientMutationId' => 'companion-correct-cas-01',
			'workDate' => '2026-12-04',
			'durationMinutes' => 30,
		]);
		$machine->expects($this->never())->method('correctCapture');

		$response = $ctrl->timeCaptureCorrect(77);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('capture_version_conflict', $response->getData()['error']['code']);
		$this->assertSame([], $cache);
	}

	public function testBookWithCasReachesMutation(): void
	{
		[$ctrl, $machine] = $this->makeController([
			'clientMutationId' => 'companion-book-cas-02',
			'expectedUpdatedAt' => '2026-12-04 10:00:00.000000',
			'workDate' => '2026-12-04',
			'durationMinutes' => 30,
		]);
		$capture = new TcTimeCaptures();
		$capture->setId(77);
		$capture->setUuid('11111111-1111-4111-8111-111111111111');
		$capture->setTicketId(16);
		$capture->setTicketNumber('HD-1');
		$capture->setUserId('alice');
		$capture->setState(TcTimeCaptures::STATE_STOPPED);
		$capture->setStartedAt('2026-12-04 09:30:00');
		$capture->setAccumulatedSeconds(1800);
		$capture->setWorkDate('2026-12-04');
		$capture->setDurationMinutes(30);
		$capture->setDescription('Ticket 16');
		$capture->setSyncState(TcTimeCaptures::SYNC_NONE);
		$capture->setUpdatedAt('2026-12-04 10:00:00.000000');
		$machine->expects($this->once())
			->method('bookCapture')
			->with(77, 'alice', '2026-12-04 10:00:00.000000', '2026-12-04', 30, '', null)
			->willReturn($capture);
		$machine->method('serializeCapture')->willReturn(['id' => 77, 'state' => 'stopped']);

		$response = $ctrl->timeCaptureAction(77, 'book');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($response->getData()['ok']);
	}
}
