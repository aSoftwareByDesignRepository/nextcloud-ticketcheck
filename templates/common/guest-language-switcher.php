<?php

/**
 * Guest portal language switcher (header placement).
 *
 * Rendered only for external/contained guests — EnrichTemplateShellContext
 * hides it for Nextcloud-managed portal users whose locale belongs to
 * their NC profile (#23). Options are the app's shipped locales
 * (l10n/*.json), injected as `guestLanguageOptions`; never hardcoded.
 *
 * @var \OCP\IL10N $l
 * @var list<array{code:string,label:string,short:string}> $guestLanguageOptions
 */

$langCode = $l->getLanguageCode();
$languageOptions = is_array($_['guestLanguageOptions'] ?? null) ? $_['guestLanguageOptions'] : [];
$normalizedLang = strtolower(str_replace('-', '_', trim((string)$langCode)));
// Selected code: exact match first, then regional-variant prefix match
// (en_GB → en), so pt_BR never double-selects alongside pt.
$selectedCode = '';
foreach ($languageOptions as $option) {
	$normalizedCode = strtolower(str_replace('-', '_', (string)($option['code'] ?? '')));
	if ($normalizedCode !== '' && $normalizedCode === $normalizedLang) {
		$selectedCode = (string)$option['code'];
		break;
	}
}
if ($selectedCode === '') {
	foreach ($languageOptions as $option) {
		$normalizedCode = strtolower(str_replace('-', '_', (string)($option['code'] ?? '')));
		if ($normalizedCode !== '' && str_starts_with($normalizedLang, $normalizedCode . '_')) {
			$selectedCode = (string)$option['code'];
			break;
		}
	}
}
?>
<?php if ($languageOptions !== []): ?>
<div class="tc-page-header__language">
	<label class="tc-page-header__language-label" for="tc-guest-language-select"><?php p($l->t('language')); ?></label>
	<select id="tc-guest-language-select"
		class="tc-page-header__language-select"
		data-tc-guest-language
		aria-label="<?php p($l->t('language')); ?>">
		<?php foreach ($languageOptions as $option): ?>
			<?php
			$code = (string)($option['code'] ?? '');
			if ($code === '') {
				continue;
			}
			$isSelected = $code === $selectedCode;
			?>
			<option value="<?php p($code); ?>"<?php if ($isSelected) {
				p(' selected');
			} ?>><?php p((string)($option['label'] ?? $code)); ?></option>
		<?php endforeach; ?>
	</select>
</div>
<?php endif; ?>
