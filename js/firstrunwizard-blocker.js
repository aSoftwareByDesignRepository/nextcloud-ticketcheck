/**
 * First Run Wizard Blocker - Early Prevention Script
 * This script runs as early as possible to prevent firstrunwizard modal
 * from appearing in guest portal contexts
 * 
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

(function () {
    'use strict';

    let observer = null;

    function isGuestPortalPath() {
        const p = window.location.pathname || '';
        return p.includes('/apps/ticketcheck/portal') || p.includes('/helpdesk/portal');
    }

    function isWizardElement(element) {
        return element instanceof Element && (
            element.id === 'firstrunwizard' ||
            element.classList.contains('first-run-wizard') ||
            element.classList.contains('firstrunwizard')
        );
    }

    function removeWizard(element) {
        const host = element.closest('.modal-container');
        (host || element).remove();
        if (observer) {
            observer.disconnect();
            observer = null;
        }
    }

    function scanForWizard(root) {
        if (!(root instanceof Element) && root !== document) {
            return false;
        }

        if (root instanceof Element && isWizardElement(root)) {
            removeWizard(root);
            return true;
        }

        const wizard = root.querySelector('#firstrunwizard, .first-run-wizard, .firstrunwizard');
        if (wizard) {
            removeWizard(wizard);
            return true;
        }
        return false;
    }

    function start() {
        if (!isGuestPortalPath() || observer || !document.documentElement) {
            return;
        }

        if (scanForWizard(document.documentElement)) {
            return;
        }

        observer = new MutationObserver(function (mutations) {
            for (const mutation of mutations) {
                if (mutation.type === 'attributes' && isWizardElement(mutation.target)) {
                    removeWizard(mutation.target);
                    return;
                }
                for (const node of mutation.addedNodes) {
                    if (scanForWizard(node)) {
                        return;
                    }
                }
            }
        });

        observer.observe(document.documentElement, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['id', 'class']
        });

        window.setTimeout(function () {
            if (observer) {
                observer.disconnect();
                observer = null;
            }
        }, 10000);
    }

    start();
})();
