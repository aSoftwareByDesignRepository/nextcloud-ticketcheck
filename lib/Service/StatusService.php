<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCP\IL10N;
use OCP\L10N\IFactory as IL10NFactory;

/**
 * Legacy status label/color helper. Delegates to TicketStatusService when available.
 */
class StatusService
{
    private IL10N $l10n;

    public function __construct(
        IL10NFactory $l10nFactory,
        private readonly ?TicketStatusService $ticketStatuses = null,
    ) {
        $this->l10n = $l10nFactory->get('ticketcheck');
    }

    public function normalize(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }
        if ($this->ticketStatuses !== null) {
            $normalized = $this->ticketStatuses->normalizeKey($status);
            // preserve unknown untouched for validation elsewhere? spec says normalize legacy aliases.
            return $normalized;
        }
        $status = strtolower(trim($status));
        return match ($status) {
            'new', 'open' => 'new',
            'in_progress', 'working', 'inprogress' => 'in_progress',
            'waiting_customer', 'waiting' => 'waiting',
            'resolved', 'closed', 'done' => 'done',
            default => $status,
        };
    }

    public function label(string $status): string
    {
        $normalized = $this->normalize($status) ?? '';
        if ($this->ticketStatuses !== null) {
            return $this->ticketStatuses->labelFor($normalized);
        }
        $map = [
            'new' => $this->l10n->t('new'),
            'in_progress' => $this->l10n->t('in_progress'),
            'waiting' => $this->l10n->t('waiting'),
            'done' => $this->l10n->t('status_done'),
        ];
        return $map[$normalized] ?? ucfirst(str_replace('_', ' ', $normalized));
    }

    public function color(string $status): string
    {
        $normalized = $this->normalize($status) ?? '';
        if ($this->ticketStatuses !== null) {
            $class = $this->ticketStatuses->stateClassFor($normalized);
            return match ($class) {
                'closed' => 'success',
                'waiting' => 'warning',
                default => in_array($normalized, ['new'], true) ? 'info' : 'primary',
            };
        }
        $colors = [
            'new' => 'info',
            'in_progress' => 'primary',
            'waiting' => 'secondary',
            'done' => 'success',
        ];
        return $colors[$normalized] ?? 'secondary';
    }

    public function isOpen(string $status): bool
    {
        $normalized = $this->normalize($status) ?? '';
        if ($this->ticketStatuses !== null) {
            return $this->ticketStatuses->isOpenKey($normalized);
        }
        return $normalized !== 'done';
    }

    public function isWaiting(string $status): bool
    {
        $normalized = $this->normalize($status) ?? '';
        if ($this->ticketStatuses !== null) {
            return $this->ticketStatuses->isWaitingKey($normalized);
        }
        return $normalized === 'waiting';
    }
}
