<?php
/**
 * Admin-only read-only review queue for set-aside inbound mail.
 *
 * Shows safe metadata only (received date, sender, subject, reason, status).
 * No mail body, no IMAP credentials, no mutation actions.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */

include __DIR__ . '/common/page-start.php';

$items = is_array($_['reviewItems'] ?? null) ? $_['reviewItems'] : [];
$total = (int)($_['reviewTotal'] ?? 0);
$limit = (int)($_['reviewLimit'] ?? 50);
$offset = (int)($_['reviewOffset'] ?? 0);
$hasPrev = !empty($_['reviewHasPrev']);
$hasNext = !empty($_['reviewHasNext']);
$backUrl = (string)($_['reviewBackUrl'] ?? '#');
$reviewError = trim((string)($_['reviewError'] ?? ''));
$shownFrom = $total > 0 ? ($offset + 1) : 0;
$shownTo = $offset + count($items);
$hasClaimedCustomer = false;
foreach ($items as $tcReviewItem) {
	if (trim((string)($tcReviewItem['customer_addr'] ?? '')) !== '') {
		$hasClaimedCustomer = true;
		break;
	}
}
?>
			<div id="tc-inbound-mail-review-page" class="tc-inbound-mail-review tc-inbound-review">
				<div class="helpdesk-mb-md">
					<a class="helpdesk-btn helpdesk-btn--secondary" href="<?php p($backUrl); ?>">
						<?php p($l->t('inbound_review_back_to_settings')); ?>
					</a>
				</div>

				<div class="helpdesk-card">
					<div class="helpdesk-card__body">
						<h2 id="tc-inbound-review-title" class="helpdesk-card__title"><?php p($l->t('inbound_review_page_title')); ?></h2>
						<p class="helpdesk-text-muted"><?php p($l->t('inbound_review_page_intro')); ?></p>
						<p class="helpdesk-text-muted"><?php p($l->t('inbound_review_next_step')); ?></p>

						<?php if ($reviewError !== ''): ?>
							<div class="helpdesk-alert helpdesk-alert--error" role="alert">
								<p class="helpdesk-alert__text"><?php p($reviewError); ?></p>
							</div>
							<div class="helpdesk-form-actions">
								<a class="helpdesk-btn helpdesk-btn--secondary" href="<?php p($backUrl); ?>">
									<?php p($l->t('inbound_review_back_to_settings')); ?>
								</a>
							</div>
						<?php else: ?>
							<p class="helpdesk-text-muted tc-inbound-review-mailbox-summary">
								<span class="tc-inbound-review-mailbox-address-label"><?php p($l->t('inbound_address_label')); ?></span>: <?php p(trim((string)($_['reviewMailboxAddress'] ?? '')) !== '' ? (string)$_['reviewMailboxAddress'] : '—'); ?>
								· <span class="tc-inbound-review-last-sync-label"><?php p($l->t('inbound_status_last_sync')); ?></span>: <?php p(trim((string)($_['reviewLastSyncAt'] ?? '')) !== '' ? (string)$_['reviewLastSyncAt'] : '—'); ?>
							</p>
							<p class="helpdesk-text-muted">
								<?php p($l->t('inbound_review_showing_count', [(string)$shownFrom, (string)$shownTo, (string)$total])); ?>
							</p>

							<?php if (empty($items)): ?>
								<div class="helpdesk-empty" role="status">
									<h3 class="helpdesk-empty__title"><?php p($l->t('inbound_review_empty_title')); ?></h3>
									<p class="helpdesk-empty__text"><?php p($l->t('inbound_review_empty_desc')); ?></p>
								</div>
							<?php else: ?>
								<!-- tc-agent-tablewrap: card-transform table (tc-table--cards + td[data-cell]) must stay painted ≤640px; the blanket .tc-table-wrap hide expects a .tc-list-cards mirror this page does not have (agent-access.css override). Without it the whole review queue is display:none on phones. -->
								<div class="tc-table-wrap tc-agent-tablewrap" role="region" tabindex="0" aria-labelledby="tc-inbound-review-title">
									<table class="helpdesk-table tc-agent-table tc-table--cards" aria-label="<?php p($l->t('inbound_review_table_label')); ?>">
										<thead>
											<tr>
												<th scope="col"><?php p($l->t('inbound_review_col_received')); ?></th>
												<th scope="col"><?php p($l->t('inbound_review_col_from')); ?></th>
												<?php if ($hasClaimedCustomer): ?>
													<th scope="col"><?php p($l->t('inbound_review_claimed_customer')); ?></th>
												<?php endif; ?>
												<th scope="col"><?php p($l->t('inbound_review_col_subject')); ?></th>
												<th scope="col"><?php p($l->t('inbound_review_col_reason')); ?></th>
												<th scope="col"><?php p($l->t('inbound_review_col_status')); ?></th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ($items as $item): ?>
												<?php
													$subject = trim((string)($item['subject'] ?? ''));
													$from = trim((string)($item['from_addr'] ?? ''));
													$claimed = trim((string)($item['customer_addr'] ?? ''));
													$reason = trim((string)($item['error'] ?? ''));
												?>
												<tr>
													<td data-cell="<?php p($l->t('inbound_review_col_received')); ?>"><?php p((string)($item['received_at'] ?? '')); ?></td>
													<td data-cell="<?php p($l->t('inbound_review_col_from')); ?>">
														<span class="tc-inbound-review-text" title="<?php p($from !== '' ? $from : $l->t('inbound_review_unknown_sender')); ?>"><?php p($from !== '' ? $from : $l->t('inbound_review_unknown_sender')); ?></span>
													</td>
													<?php if ($hasClaimedCustomer): ?>
														<td data-cell="<?php p($l->t('inbound_review_claimed_customer')); ?>">
															<span class="tc-inbound-review-text" title="<?php p($claimed); ?>"><?php p($claimed !== '' ? $claimed : '—'); ?></span>
														</td>
													<?php endif; ?>
													<td data-cell="<?php p($l->t('inbound_review_col_subject')); ?>">
														<span class="tc-inbound-review-text" title="<?php p($subject !== '' ? $subject : $l->t('inbound_review_no_subject')); ?>"><?php p($subject !== '' ? $subject : $l->t('inbound_review_no_subject')); ?></span>
													</td>
													<td data-cell="<?php p($l->t('inbound_review_col_reason')); ?>">
														<?php p((string)($item['action_label'] ?? '')); ?>
														<?php if ($reason !== ''): ?>
															<span class="helpdesk-text-muted">(<?php p($reason); ?>)</span>
														<?php endif; ?>
													</td>
													<td data-cell="<?php p($l->t('inbound_review_col_status')); ?>"><?php p($l->t('inbound_review_status_unread')); ?></td>
												</tr>
											<?php endforeach; ?>
										</tbody>
									</table>
								</div>

								<nav class="helpdesk-form-actions" aria-label="<?php p($l->t('inbound_review_pagination')); ?>">
									<?php if ($hasPrev): ?>
										<a class="helpdesk-btn helpdesk-btn--secondary" href="<?php p((string)($_['reviewPrevUrl'] ?? $backUrl)); ?>"><?php p($l->t('inbound_review_prev')); ?></a>
									<?php endif; ?>
									<?php if ($hasNext): ?>
										<a class="helpdesk-btn helpdesk-btn--secondary" href="<?php p((string)($_['reviewNextUrl'] ?? $backUrl)); ?>"><?php p($l->t('inbound_review_next')); ?></a>
									<?php endif; ?>
								</nav>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				</div>
			</div>
<?php include __DIR__ . '/common/page-end.php';
