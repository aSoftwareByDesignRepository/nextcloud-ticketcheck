<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Controller;

use OCA\Ticketcheck\Controller\ProjectRequestTemplateController;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\RequestTemplateService;
use OCP\IRequest;
use OCP\IL10N;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Template admin API audience gates (spec request-templates-2026-12-12
 * FM-04): no project access → uniform project_not_found 404 identical
 * to a missing project; access without manage rights → access_denied
 * 403; cross-project template → template_not_found 404; service
 * validation maps to 409/422 with a fields map; activity events carry
 * the template name only (never the body).
 */
final class ProjectRequestTemplateControllerTest extends TestCase
{
	private RequestTemplateService $service;
	private PermissionService $permissions;
	private ProjectService $projects;
	private IRequest $request;
	private ActivityEventService $activity;
	private bool $guest = false;
	private bool $canAccess = true;
	private bool $canManage = true;
	private bool $projectExists = true;

	protected function setUp(): void
	{
		$this->service = $this->createMock(RequestTemplateService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->projects = $this->createMock(ProjectService::class);
		$this->request = $this->createMock(IRequest::class);
		$this->activity = $this->createMock(ActivityEventService::class);
		$this->guest = false;
		$this->canAccess = true;
		$this->canManage = true;
		$this->projectExists = true;

		$this->permissions->method('isGuest')->willReturnCallback(fn (): bool => $this->guest);
		$this->permissions->method('canAccessProject')->willReturnCallback(fn (): bool => $this->canAccess);
		$this->permissions->method('canManageProjectMembers')->willReturnCallback(fn (): bool => $this->canManage);
		$this->permissions->method('getCurrentUserId')->willReturn('boss');
		$this->projects->method('getProject')->willReturnCallback(
			fn (int $id): ?array => $this->projectExists ? ['id' => $id, 'name' => 'IT'] : null
		);
	}

	private function controller(): ProjectRequestTemplateController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $key, array $params = []): string => $key
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);

		return new ProjectRequestTemplateController(
			'ticketcheck',
			$this->request,
			$this->service,
			$this->projects,
			$this->permissions,
			$this->activity,
			$factory,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function assertProjectNotFound404($response): void
	{
		$this->assertSame(404, $response->getStatus());
		$this->assertSame([
			'success' => false,
			'error_code' => 'project_not_found',
			'error' => 'project_not_found',
		], $response->getData());
	}

	public function testNonMemberListIsUniform404IdenticalToMissingProject(): void
	{
		// A true outsider holds NEITHER project access NOR manage rights.
		// (SF-7: manage rights alone now satisfy access — see
		// testManageOnlyUserIsNot404 below; the 404-uniformity leg must
		// therefore clear both flags to model "no access".)
		$this->canAccess = false;
		$this->canManage = false;
		$noAccess = $this->controller()->listTemplates(7);

		$this->projectExists = false;
		$this->canAccess = true;
		$missing = $this->controller()->listTemplates(7);

		$this->assertProjectNotFound404($noAccess);
		$this->assertSame($missing->getData(), $noAccess->getData());
		$this->assertSame($missing->getStatus(), $noAccess->getStatus());
	}

	/**
	 * SF-7: a dedicated app-admin uid who can manage the project but is
	 * neither agent nor member (canAccessProject=false,
	 * canManageProjectMembers=true) must not receive the uniform 404 —
	 * manage rights satisfy access in the audience split.
	 */
	public function testManageOnlyUserIsNot404(): void
	{
		$this->canAccess = false;
		$this->canManage = true;
		$this->service->method('listForProjectAdmin')->willReturn([]);

		$response = $this->controller()->listTemplates(7);

		$this->assertSame(200, $response->getStatus());
	}

	public function testGuestGetsUniform404OnEveryVerb(): void
	{
		$this->guest = true;
		$this->assertProjectNotFound404($this->controller()->listTemplates(7));
		$this->assertProjectNotFound404($this->controller()->createTemplate(7));
		$this->assertProjectNotFound404($this->controller()->updateTemplate(7, 1));
		$this->assertProjectNotFound404($this->controller()->deleteTemplate(7, 1));
	}

	public function testMemberWithoutManageGetsAccessDenied403(): void
	{
		$this->canManage = false;
		$response = $this->controller()->listTemplates(7);
		$this->assertSame(403, $response->getStatus());
		$this->assertSame('access_denied', $response->getData()['error_code']);
	}

	public function testCrossProjectTemplateIsTemplateNotFound404(): void
	{
		$this->service->method('update')->willThrowException(new \Exception('Template not found'));
		$response = $this->controller()->updateTemplate(7, 99);
		$this->assertSame(404, $response->getStatus());
		$this->assertSame('template_not_found', $response->getData()['error_code']);
	}

	public function testValidationMapsTo422WithFields(): void
	{
		$this->service->method('create')->willThrowException(
			new ValidationException(['name' => 'name_required'], 'name_required')
		);
		$response = $this->controller()->createTemplate(7);
		$this->assertSame(422, $response->getStatus());
		$this->assertSame('name_required', $response->getData()['error_code']);
		$this->assertArrayHasKey('name', $response->getData()['fields']);
	}

	public function testLimitAndDuplicateMapTo409(): void
	{
		$this->service->method('create')->willThrowException(
			new ValidationException(['name' => 'template_limit_reached'], 'template_limit_reached')
		);
		$response = $this->controller()->createTemplate(7);
		$this->assertSame(409, $response->getStatus());
		$this->assertSame('template_limit_reached', $response->getData()['error_code']);

		$this->service->method('create')->willThrowException(
			new ValidationException(['name' => 'template_name_exists'], 'template_name_exists')
		);
		$response = $this->controller()->createTemplate(7);
		$this->assertSame(409, $response->getStatus());
		$this->assertSame('template_name_exists', $response->getData()['error_code']);
	}

	public function testCreateSuccessEmitsActivityWithNameOnly(): void
	{
		$this->activity->expects($this->once())
			->method('logProjectGroupEvent')
			->with(
				'boss',
				7,
				'IT',
				'request_template_created',
				$this->callback(static fn (array $extra): bool =>
					($extra['template_name'] ?? null) === 'Equipment'
					&& !isset($extra['body']))
			);
		$this->service->method('create')->willReturn(['id' => 5, 'name' => 'Equipment']);

		$response = $this->controller()->createTemplate(7);
		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->getData()['success']);
		$this->assertSame('Equipment', $response->getData()['template']['name']);
	}

	public function testListDelegatesToService(): void
	{
		$this->service->method('listForProjectAdmin')->willReturn([['id' => 1, 'name' => 'A']]);
		$response = $this->controller()->listTemplates(7);
		$this->assertSame([['id' => 1, 'name' => 'A']], $response->getData()['templates']);
	}

	public function testDecodeJsonPayloadRejectsMalformedAndOversize(): void
	{
		$method = new \ReflectionMethod($this->controller(), 'decodeJsonPayload');

		$malformed = $method->invoke($this->controller(), '{bad json');
		$this->assertSame(422, $malformed->getStatus());
		$this->assertSame('malformed_json', $malformed->getData()['error_code']);

		$scalar = $method->invoke($this->controller(), '"just a string"');
		$this->assertSame(422, $scalar->getStatus());
		$this->assertSame('malformed_json', $scalar->getData()['error_code']);

		$oversize = $method->invoke($this->controller(), str_repeat('x', 262145));
		$this->assertSame(422, $oversize->getStatus());
		$this->assertSame('body_too_long', $oversize->getData()['error_code']);

		$this->assertSame([], $method->invoke($this->controller(), ''));
		$this->assertSame(['name' => 'Ok'], $method->invoke($this->controller(), '{"name":"Ok"}'));
	}

	public function testUpdateSuccessEmitsUpdatedActivity(): void
	{
		$this->activity->expects($this->once())
			->method('logProjectGroupEvent')
			->with(
				'boss',
				7,
				'IT',
				'request_template_updated',
				$this->callback(static fn (array $extra): bool =>
					($extra['template_name'] ?? null) === 'Equipment' && !isset($extra['body']))
			);
		$this->service->method('update')->willReturn(['id' => 5, 'name' => 'Equipment']);

		$response = $this->controller()->updateTemplate(7, 5);
		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->getData()['success']);
	}

	public function testDeleteSuccessEmitsDeletedActivityWithReturnedName(): void
	{
		$this->activity->expects($this->once())
			->method('logProjectGroupEvent')
			->with(
				'boss',
				7,
				'IT',
				'request_template_deleted',
				$this->callback(static fn (array $extra): bool =>
					($extra['template_name'] ?? null) === 'Equipment' && !isset($extra['body']))
			);
		$this->service->method('delete')->willReturn('Equipment');

		$response = $this->controller()->deleteTemplate(7, 5);
		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->getData()['success']);
	}

	public function testLockContentionMapsTo409SaveInProgress(): void
	{
		$this->service->method('update')->willThrowException(
			new \Exception('Another ticket workflow involving one of these tickets is already in progress. Please try again.')
		);
		$response = $this->controller()->updateTemplate(7, 5);
		$this->assertSame(409, $response->getStatus());
		$this->assertSame('save_in_progress', $response->getData()['error_code']);
	}
}
