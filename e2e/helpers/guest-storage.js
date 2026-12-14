'use strict';

const fs = require('fs');
const path = require('path');

/**
 * Guest portal must never inherit agent storageState from playwright.config.
 * Prefer E2E_GUEST_STORAGE_STATE / .auth/guest-storage-state.json from global-setup.
 */
function resolveGuestStorageState() {
	return resolveStorageState('E2E_GUEST_STORAGE_STATE', 'guest-storage-state.json');
}

/**
 * Internal requester (NC user in helpdesk_requesters) — same isolation rule:
 * never inherit agent storageState. See e2e/requester-portal.spec.js.
 */
function resolveRequesterStorageState() {
	return resolveStorageState('E2E_REQUESTER_STORAGE_STATE', 'requester-storage-state.json');
}

/**
 * Project-only staff (#18): NC user whose only staff access is a direct or
 * group-linked project membership (no agent/admin group). Env:
 * E2E_PROJECTMEMBER_STORAGE_STATE / .auth/projectmember-storage-state.json
 * (global-setup writes it from E2E_PROJECTMEMBER_USER/PASSWORD).
 */
function resolveProjectMemberStorageState() {
	return resolveStorageState('E2E_PROJECTMEMBER_STORAGE_STATE', 'projectmember-storage-state.json');
}

/**
 * Generic per-label resolver: requester2 (second isolation user) and
 * dualrole (staff+requester). Env: E2E_<LABEL>_STORAGE_STATE.
 */
function resolveStorageStateFor(label) {
	const env = `E2E_${label.toUpperCase()}_STORAGE_STATE`;
	return resolveStorageState(env, `${label}-storage-state.json`);
}

function resolveStorageState(envVar, filename) {
	if (process.env[envVar]) {
		const resolved = path.resolve(process.env[envVar]);
		if (fs.existsSync(resolved)) {
			return resolved;
		}
	}
	const autoPath = path.join(__dirname, '..', '..', '.auth', filename);
	if (fs.existsSync(autoPath)) {
		return autoPath;
	}
	return { cookies: [], origins: [] };
}

module.exports = { resolveGuestStorageState, resolveRequesterStorageState, resolveProjectMemberStorageState, resolveStorageStateFor };
