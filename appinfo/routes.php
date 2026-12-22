<?php

declare(strict_types=1);

/**
 * Routes for the helpdesk app
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

return [
    'routes' => [
        // Main page route - redirects to dashboard
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        ['name' => 'page#needsRole', 'url' => '/needs-role', 'verb' => 'GET'],

        // "My requests" — dual-role staff surface for own requester tickets
        ['name' => 'myRequests#index', 'url' => '/my-requests', 'verb' => 'GET'],
        ['name' => 'requesterCompanion#index', 'url' => '/companion/api/v1/requester/tickets', 'verb' => 'GET'],
        ['name' => 'requesterCompanion#create', 'url' => '/companion/api/v1/requester/tickets', 'verb' => 'POST'],
        ['name' => 'requesterCompanion#createOptions', 'url' => '/companion/api/v1/requester/create-options', 'verb' => 'GET'],
        ['name' => 'requesterCompanion#show', 'url' => '/companion/api/v1/requester/tickets/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'requesterCompanion#reply', 'url' => '/companion/api/v1/requester/tickets/{id}/reply', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'requesterCompanion#download', 'url' => '/companion/api/v1/requester/tickets/{id}/attachments/{attachmentId}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+', 'attachmentId' => '\\d+']],
        // Per-project request templates, companion read (spec: request-templates-2026-12-12 FM-08).
        ['name' => 'requesterCompanion#templates', 'url' => '/companion/api/v1/requester/projects/{projectId}/templates', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],

        // Dashboard routes
        ['name' => 'dashboard#index', 'url' => '/dashboard', 'verb' => 'GET'],
        ['name' => 'dashboard#getStats', 'url' => '/api/dashboard/stats', 'verb' => 'GET'],
        ['name' => 'dashboard#getCustomerAnalytics', 'url' => '/api/dashboard/customers/{customerId}/analytics', 'verb' => 'GET', 'requirements' => ['customerId' => '\\d+']],
        ['name' => 'dashboard#getProjectAnalytics', 'url' => '/api/dashboard/projects/{projectId}/analytics', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'dashboard#getSystemAnalytics', 'url' => '/api/dashboard/system/analytics', 'verb' => 'GET'],

        // Ticket management routes
        ['name' => 'ticket#index', 'url' => '/tickets', 'verb' => 'GET'],
        ['name' => 'ticket#kanban', 'url' => '/tickets/kanban', 'verb' => 'GET'],
        ['name' => 'ticket#create', 'url' => '/tickets/create', 'verb' => 'GET'],
        ['name' => 'ticket#store', 'url' => '/tickets', 'verb' => 'POST'],
        ['name' => 'ticket#show', 'url' => '/tickets/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#edit', 'url' => '/tickets/{id}/edit', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#update', 'url' => '/tickets/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#updatePost', 'url' => '/tickets/{id}/update', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#delete', 'url' => '/tickets/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#changeStatus', 'url' => '/tickets/{id}/status', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#assign', 'url' => '/tickets/{id}/assign', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#inviteCustomer', 'url' => '/tickets/{id}/invite-customer', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#merge', 'url' => '/tickets/{id}/merge', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#split', 'url' => '/api/tickets/{id}/split', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#getLinks', 'url' => '/api/tickets/{id}/links', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#addLink', 'url' => '/api/tickets/{id}/links', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#removeLink', 'url' => '/api/tickets/{id}/links', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#getCoAssignees', 'url' => '/api/tickets/{id}/co-assignees', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#addCoAssignee', 'url' => '/api/tickets/{id}/co-assignees', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#removeCoAssignee', 'url' => '/api/tickets/{id}/co-assignees/{userId}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#assignTeam', 'url' => '/api/tickets/{id}/teams', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#unassignTeam', 'url' => '/api/tickets/{id}/teams/{groupId}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#claimTeamTicket', 'url' => '/api/tickets/{id}/claim', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#assignableGroups', 'url' => '/api/tickets/{id}/assignable-groups', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#bulkAddCoAssignee', 'url' => '/api/tickets/co-assignees/bulk', 'verb' => 'POST'],
        ['name' => 'ticket#getWatchers', 'url' => '/api/tickets/{id}/watchers', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#addWatcher', 'url' => '/api/tickets/{id}/watchers', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#removeWatcher', 'url' => '/api/tickets/{id}/watchers/{userId}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#getProjectUsers', 'url' => '/api/tickets/projects/{projectId}/users', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'ticket#searchAssignableUsers', 'url' => '/api/tickets/{id}/assignable-users', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        // Bulk assign picker — helpdesk agents/admins only (no raw UID typing).
        ['name' => 'ticket#searchBulkAssignableUsers', 'url' => '/api/tickets/assignable-users', 'verb' => 'GET'],

        // Search/filter are handled by ticket#index with query params; no separate endpoints
        // (removed ticket#search and ticket#filter - no controller methods)

        // Comment routes — lifecycle management (edit/visibility/delete/purge/move)
        ['name' => 'ticket#addComment', 'url' => '/tickets/{id}/comments', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#updateComment', 'url' => '/tickets/{id}/comments/{commentId}/update', 'verb' => 'POST', 'requirements' => ['id' => '\\d+', 'commentId' => '\\d+']],
        ['name' => 'ticket#deleteComment', 'url' => '/tickets/{id}/comments/{commentId}/delete', 'verb' => 'POST', 'requirements' => ['id' => '\\d+', 'commentId' => '\\d+']],
        ['name' => 'ticket#purgeComment', 'url' => '/tickets/{id}/comments/{commentId}/purge', 'verb' => 'POST', 'requirements' => ['id' => '\\d+', 'commentId' => '\\d+']],
        ['name' => 'ticket#moveComments', 'url' => '/tickets/{id}/comments/move', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],

        // Attachment routes
        ['name' => 'ticket#uploadAttachment', 'url' => '/tickets/{id}/attachments', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],

        // Attach from Nextcloud Files (actor-scoped copy)
        ['name' => 'ticket#attachFileFromNextcloud', 'url' => '/tickets/{id}/attachments/from-files', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#downloadAttachment', 'url' => '/tickets/{ticketId}/attachments/{attachmentId}', 'verb' => 'GET', 'requirements' => ['ticketId' => '\\d+', 'attachmentId' => '\\d+']],
        ['name' => 'ticket#deleteAttachment', 'url' => '/tickets/{ticketId}/attachments/{attachmentId}', 'verb' => 'DELETE', 'requirements' => ['ticketId' => '\\d+', 'attachmentId' => '\\d+']],

        // Export routes (admin CSV export UI + API)
        ['name' => 'export#index', 'url' => '/export', 'verb' => 'GET'],
        ['name' => 'export#getOptions', 'url' => '/api/export/options', 'verb' => 'GET'],
        ['name' => 'export#searchAssignees', 'url' => '/api/export/assignees', 'verb' => 'GET'],
        ['name' => 'export#preview', 'url' => '/api/export/preview', 'verb' => 'GET'],
        ['name' => 'export#exportTickets', 'url' => '/api/export/tickets/csv', 'verb' => 'POST'],
        ['name' => 'export#exportProjects', 'url' => '/api/export/projects/csv', 'verb' => 'POST'],

        // Legacy ticket export (admin-only; prefer /export UI)
        ['name' => 'ticket#exportCsv', 'url' => '/tickets/export/csv', 'verb' => 'GET'],
        ['name' => 'ticket#exportPdf', 'url' => '/tickets/{id}/export/pdf', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],

        // API routes for AJAX calls
        ['name' => 'ticket#apiIndex', 'url' => '/api/tickets', 'verb' => 'GET'],
        ['name' => 'ticket#apiStore', 'url' => '/api/tickets', 'verb' => 'POST'],
        ['name' => 'ticket#searchMergeTargets', 'url' => '/api/tickets/merge-targets', 'verb' => 'GET'],
        ['name' => 'ticket#searchFilterOptions', 'url' => '/api/tickets/filter-options', 'verb' => 'GET'],
        ['name' => 'ticket#apiShow', 'url' => '/api/tickets/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#apiUpdate', 'url' => '/api/tickets/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#apiDelete', 'url' => '/api/tickets/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'ticket#bulkAction', 'url' => '/api/tickets/bulk', 'verb' => 'POST'],

        // Customer Portal routes (for guest users)
        ['name' => 'customerPortal#index', 'url' => '/portal', 'verb' => 'GET'],
        ['name' => 'customerPortal#myTickets', 'url' => '/portal/tickets', 'verb' => 'GET'],
        ['name' => 'customerPortal#projectTickets', 'url' => '/portal/projects/{projectId}/tickets', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'customerPortal#createTicket', 'url' => '/portal/tickets/create', 'verb' => 'GET'],
        ['name' => 'customerPortal#storeTicket', 'url' => '/portal/tickets', 'verb' => 'POST'],
        ['name' => 'customerPortal#viewTicket', 'url' => '/portal/tickets/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customerPortal#getTicketLinks', 'url' => '/portal/api/tickets/{id}/links', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customerPortal#submitSurvey', 'url' => '/portal/tickets/{id}/survey', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customerPortal#addReply', 'url' => '/portal/tickets/{id}/reply', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customerPortal#uploadAttachment', 'url' => '/portal/tickets/{id}/attachments', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customerPortal#attachFileFromFiles', 'url' => '/portal/tickets/{id}/attachments/from-files', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customerPortal#downloadAttachment', 'url' => '/portal/tickets/{id}/attachments/{attachmentId}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+', 'attachmentId' => '\\d+']],
        ['name' => 'customerPortal#checkRateLimitStatus', 'url' => '/portal/rate-limit/status', 'verb' => 'GET'],
        // Logout uses POST so it cannot be triggered via cross-site GET (logout-CSRF protection).
        ['name' => 'customerPortal#logout', 'url' => '/portal/logout', 'verb' => 'POST'],

        // Knowledge Base routes
        ['name' => 'knowledgeBase#index', 'url' => '/kb', 'verb' => 'GET'],
        ['name' => 'knowledgeBase#search', 'url' => '/kb/search', 'verb' => 'GET'],
        ['name' => 'knowledgeBase#kpIndex', 'url' => '/kp', 'verb' => 'GET'],
        ['name' => 'knowledgeBase#kpSearch', 'url' => '/kp/search', 'verb' => 'GET'],
        // Specific routes must come before parameterized routes
        ['name' => 'knowledgeBase#create', 'url' => '/kb/articles/create', 'verb' => 'GET'],
        ['name' => 'knowledgeBase#store', 'url' => '/kb/articles', 'verb' => 'POST'],
        ['name' => 'knowledgeBase#edit', 'url' => '/kb/articles/{id}/edit', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#markHelpful', 'url' => '/kb/articles/{id}/helpful', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#article', 'url' => '/kb/articles/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#kpArticle', 'url' => '/kp/articles/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#update', 'url' => '/kb/articles/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#delete', 'url' => '/kb/articles/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],

        // KB Image routes
        ['name' => 'knowledgeBase#uploadImage', 'url' => '/kb/images/upload', 'verb' => 'POST'],
        ['name' => 'knowledgeBase#getImage', 'url' => '/kb/images/{filename}', 'verb' => 'GET'],

        // KB Comment routes
        ['name' => 'knowledgeBase#addComment', 'url' => '/kb/articles/{id}/comments', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#getComments', 'url' => '/kb/articles/{id}/comments', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],

        // KB Category management (settings)
        ['name' => 'settings#listKBCategories', 'url' => '/api/settings/kb-categories', 'verb' => 'GET'],
        ['name' => 'settings#createKBCategory', 'url' => '/api/settings/kb-categories', 'verb' => 'POST'],
        ['name' => 'settings#updateKBCategory', 'url' => '/api/settings/kb-categories/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'settings#deleteKBCategory', 'url' => '/api/settings/kb-categories/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],

        // Customer Portal KB routes
        ['name' => 'customerPortal#knowledgeBase', 'url' => '/portal/kb', 'verb' => 'GET'],
        ['name' => 'customerPortal#kbArticle', 'url' => '/portal/kb/articles/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customerPortal#kpKnowledgeBase', 'url' => '/portal/kp', 'verb' => 'GET'],
        ['name' => 'customerPortal#kpArticle', 'url' => '/portal/kp/articles/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#portalMarkHelpful', 'url' => '/portal/kb/articles/{id}/helpful', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#portalAddComment', 'url' => '/portal/kb/articles/{id}/comments', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'knowledgeBase#portalGetComments', 'url' => '/portal/kb/articles/{id}/comments', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],

        // Settings routes
        // Inbound email webhook (Mailgun/generic)
        ['name' => 'inboundEmail#webhook', 'url' => '/inbound-email/webhook', 'verb' => 'POST'],

        ['name' => 'settings#index', 'url' => '/settings', 'verb' => 'GET'],
        // Keep the requirement literal (route files load without the app autoloader).
        // tests/Unit/Controller/SettingsPagesContractTest pins it to SettingsSectionCatalog::routeRequirement().
        ['name' => 'settings#section', 'url' => '/settings/{section}', 'verb' => 'GET',
            'requirements' => ['section' => 'access|categories|statuses|resources|time-capture|comments|email|inbound-mail|mail-status|knowledge-base|kb-categories|escalation|sla|license|support|about|agent|transfer']],
        ['name' => 'settings#listTicketCategories', 'url' => '/api/settings/ticket-categories', 'verb' => 'GET'],
        ['name' => 'settings#createTicketCategory', 'url' => '/api/settings/ticket-categories', 'verb' => 'POST'],
        ['name' => 'settings#updateTicketCategory', 'url' => '/api/settings/ticket-categories/{key}', 'verb' => 'PUT', 'requirements' => ['key' => '[a-z0-9-]+']],
        ['name' => 'settings#deleteTicketCategory', 'url' => '/api/settings/ticket-categories/{key}', 'verb' => 'DELETE', 'requirements' => ['key' => '[a-z0-9-]+']],
        ['name' => 'settings#reorderTicketCategories', 'url' => '/api/settings/ticket-categories/reorder', 'verb' => 'POST'],
        ['name' => 'settings#exportTicketCategories', 'url' => '/api/settings/ticket-categories/export', 'verb' => 'GET'],
        ['name' => 'settings#importTicketCategories', 'url' => '/api/settings/ticket-categories/import', 'verb' => 'POST'],
        ['name' => 'settings#setDefaultTicketCategory', 'url' => '/api/settings/ticket-categories/default', 'verb' => 'POST'],

        ['name' => 'settings#listTicketStatuses', 'url' => '/api/settings/ticket-statuses', 'verb' => 'GET'],
        ['name' => 'settings#createTicketStatus', 'url' => '/api/settings/ticket-statuses', 'verb' => 'POST'],
        ['name' => 'settings#updateTicketStatus', 'url' => '/api/settings/ticket-statuses/{key}', 'verb' => 'PUT', 'requirements' => ['key' => '[a-z0-9_]{1,32}']],
        ['name' => 'settings#deleteTicketStatus', 'url' => '/api/settings/ticket-statuses/{key}', 'verb' => 'DELETE', 'requirements' => ['key' => '[a-z0-9_]{1,32}']],
        ['name' => 'settings#reorderTicketStatuses', 'url' => '/api/settings/ticket-statuses/reorder', 'verb' => 'POST'],
        ['name' => 'settings#exportTicketStatuses', 'url' => '/api/settings/ticket-statuses/export', 'verb' => 'GET'],
        ['name' => 'settings#importTicketStatuses', 'url' => '/api/settings/ticket-statuses/import', 'verb' => 'POST'],
        ['name' => 'settings#listTicketResources', 'url' => '/api/settings/ticket-resources', 'verb' => 'GET'],
        ['name' => 'settings#createTicketResource', 'url' => '/api/settings/ticket-resources', 'verb' => 'POST'],
        ['name' => 'settings#updateTicketResource', 'url' => '/api/settings/ticket-resources/{key}', 'verb' => 'PUT', 'requirements' => ['key' => '[a-z0-9-]+']],
        ['name' => 'settings#deleteTicketResource', 'url' => '/api/settings/ticket-resources/{key}', 'verb' => 'DELETE', 'requirements' => ['key' => '[a-z0-9-]+']],
        ['name' => 'settings#reorderTicketResources', 'url' => '/api/settings/ticket-resources/reorder', 'verb' => 'POST'],
        ['name' => 'settings#exportTicketResources', 'url' => '/api/settings/ticket-resources/export', 'verb' => 'GET'],
        ['name' => 'settings#importTicketResources', 'url' => '/api/settings/ticket-resources/import', 'verb' => 'POST'],
        ['name' => 'settings#updateEmail', 'url' => '/settings/email', 'verb' => 'POST'],
        ['name' => 'settings#updateKnowledgeBase', 'url' => '/settings/knowledge-base', 'verb' => 'POST'],
        ['name' => 'settings#updateSla', 'url' => '/settings/sla', 'verb' => 'POST'],
        ['name' => 'settings#updateTimeCapture', 'url' => '/settings/time-capture', 'verb' => 'POST'],
        ['name' => 'settings#updateComments', 'url' => '/settings/comments', 'verb' => 'POST'],
        ['name' => 'settings#updateAppAccess', 'url' => '/settings/app-access', 'verb' => 'POST'],
        ['name' => 'settings#getAppAccessPreview', 'url' => '/api/settings/app-access/preview', 'verb' => 'GET'],
        ['name' => 'settings#searchNextcloudGroups', 'url' => '/api/settings/groups/search', 'verb' => 'GET'],
        ['name' => 'settings#searchNextcloudUsers', 'url' => '/api/settings/users/search', 'verb' => 'GET'],

        ['name' => 'settings#testEmail', 'url' => '/api/settings/test-email', 'verb' => 'POST'],

        // Inbound mailbox (IMAP) administration — settings section + probes
        ['name' => 'settings#inboundImapStatus', 'url' => '/api/settings/inbound-imap/status', 'verb' => 'GET'],
        ['name' => 'settings#inboundImapSave', 'url' => '/api/settings/inbound-imap', 'verb' => 'POST'],
        ['name' => 'settings#inboundImapTest', 'url' => '/api/settings/inbound-imap/test', 'verb' => 'POST'],
        ['name' => 'settings#inboundImapEnable', 'url' => '/api/settings/inbound-imap/enable', 'verb' => 'POST'],
        ['name' => 'settings#inboundImapDisable', 'url' => '/api/settings/inbound-imap/disable', 'verb' => 'POST'],
        ['name' => 'settings#inboundImapDismissIgnored', 'url' => '/api/settings/inbound-imap/dismiss-review', 'verb' => 'POST'],
        ['name' => 'settings#inboundImapOauthBegin', 'url' => '/api/settings/inbound-imap/oauth/begin', 'verb' => 'GET'],
        ['name' => 'settings#inboundImapOauthCallback', 'url' => '/api/settings/inbound-imap/oauth/callback', 'verb' => 'GET'],
        ['name' => 'settings#inboundMailReview', 'url' => '/settings/inbound-mail/review', 'verb' => 'GET'],

        // Standalone project/customer management is handled by dedicated controllers.

        // Escalation rules
        ['name' => 'settings#getEscalationRules', 'url' => '/api/settings/escalation-rules', 'verb' => 'GET'],
        ['name' => 'settings#createEscalationRule', 'url' => '/api/settings/escalation-rules', 'verb' => 'POST'],
        ['name' => 'settings#updateEscalationRule', 'url' => '/api/settings/escalation-rules/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'settings#deleteEscalationRule', 'url' => '/api/settings/escalation-rules/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],

        // Project Management routes (new simple approach)
        ['name' => 'project#index', 'url' => '/projects', 'verb' => 'GET'],
        ['name' => 'project#create', 'url' => '/projects/create', 'verb' => 'GET'],
        ['name' => 'project#edit', 'url' => '/projects/{id}/edit', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'project#show', 'url' => '/projects/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'project#store', 'url' => '/api/projects', 'verb' => 'POST'],
        ['name' => 'project#update', 'url' => '/api/projects/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'project#delete', 'url' => '/api/projects/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],

        // Project member routes
        ['name' => 'projectMember#addMember', 'url' => '/api/projects/{projectId}/members', 'verb' => 'POST', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectMember#removeMember', 'url' => '/api/projects/{projectId}/members/{userId}', 'verb' => 'DELETE', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectMember#updateRole', 'url' => '/api/projects/{projectId}/members/{userId}', 'verb' => 'PUT', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectMember#getMembers', 'url' => '/api/projects/{projectId}/members', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectMember#getAvailableUsers', 'url' => '/api/users/available', 'verb' => 'GET'],
        ['name' => 'projectMember#bulkAdd', 'url' => '/api/projects/{projectId}/members/bulk', 'verb' => 'POST', 'requirements' => ['projectId' => '\\d+']],

        // Project group-link routes (spec: project-group-membership-2026-11-29 §9.2).
        // `groups/search` is registered BEFORE any parameterized {groupId}
        // route so 'search' can never bind as a gid.
        ['name' => 'projectGroup#searchGroups', 'url' => '/api/projects/{projectId}/groups/search', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectGroup#listGroups', 'url' => '/api/projects/{projectId}/groups', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectGroup#linkGroup', 'url' => '/api/projects/{projectId}/groups', 'verb' => 'POST', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectGroup#updateGroupRole', 'url' => '/api/projects/{projectId}/groups/{groupId}', 'verb' => 'PUT', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectGroup#unlinkGroup', 'url' => '/api/projects/{projectId}/groups/{groupId}', 'verb' => 'DELETE', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectGroup#getEffectiveMembers', 'url' => '/api/projects/{projectId}/members/effective', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],

        // Per-project requester intake (spec: requester-intake-2026-12-09).
        ['name' => 'projectRequesterIntake#getIntake', 'url' => '/api/projects/{projectId}/intake', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectRequesterIntake#updateIntake', 'url' => '/api/projects/{projectId}/intake', 'verb' => 'PUT', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectRequesterIntake#listRequesterGroups', 'url' => '/api/projects/{projectId}/requester-groups', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectRequesterIntake#linkRequesterGroup', 'url' => '/api/projects/{projectId}/requester-groups', 'verb' => 'POST', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectRequesterIntake#unlinkRequesterGroup', 'url' => '/api/projects/{projectId}/requester-groups/{groupId}', 'verb' => 'DELETE', 'requirements' => ['projectId' => '\\d+']],

        // Per-project request templates (spec: request-templates-2026-12-12 FM-04).
        ['name' => 'projectRequestTemplate#listTemplates', 'url' => '/api/projects/{projectId}/request-templates', 'verb' => 'GET', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectRequestTemplate#createTemplate', 'url' => '/api/projects/{projectId}/request-templates', 'verb' => 'POST', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'projectRequestTemplate#updateTemplate', 'url' => '/api/projects/{projectId}/request-templates/{templateId}', 'verb' => 'PUT', 'requirements' => ['projectId' => '\\d+', 'templateId' => '\\d+']],
        ['name' => 'projectRequestTemplate#deleteTemplate', 'url' => '/api/projects/{projectId}/request-templates/{templateId}', 'verb' => 'DELETE', 'requirements' => ['projectId' => '\\d+', 'templateId' => '\\d+']],

        // Customer Management routes
        ['name' => 'customer#index', 'url' => '/customers', 'verb' => 'GET'],
        ['name' => 'customer#create', 'url' => '/customers/create', 'verb' => 'GET'],
        ['name' => 'customer#show', 'url' => '/customers/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customer#edit', 'url' => '/customers/{id}/edit', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customer#store', 'url' => '/api/customers', 'verb' => 'POST'],
        ['name' => 'customer#update', 'url' => '/api/customers/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'customer#delete', 'url' => '/api/customers/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],

        // Guest User Management routes
        ['name' => 'guestUser#index', 'url' => '/guests', 'verb' => 'GET'],
        ['name' => 'guestUser#create', 'url' => '/guests/create', 'verb' => 'GET'],
        ['name' => 'guestUser#edit', 'url' => '/guests/{userId}/edit', 'verb' => 'GET'],
        ['name' => 'guestUser#store', 'url' => '/api/guests', 'verb' => 'POST'],
        ['name' => 'guestUser#update', 'url' => '/api/guests/{userId}', 'verb' => 'PUT'],
        ['name' => 'guestUser#delete', 'url' => '/api/guests/{userId}', 'verb' => 'DELETE'],
        ['name' => 'guestUser#resetPassword', 'url' => '/api/guests/{userId}/reset-password', 'verb' => 'POST'],
        ['name' => 'guestUser#grantProjectAccess', 'url' => '/api/guests/{userId}/projects/{projectId}', 'verb' => 'POST', 'requirements' => ['projectId' => '\\d+']],
        ['name' => 'guestUser#revokeProjectAccess', 'url' => '/api/guests/{userId}/projects/{projectId}', 'verb' => 'DELETE', 'requirements' => ['projectId' => '\\d+']],

        // Per-ticket opt-out for the account-less external mail leg (NH-02) —
        // public capability-token link mailed inside external notifications.
        ['name' => 'externalMailOptout#confirm', 'url' => '/extmail/optout', 'verb' => 'GET'],
        ['name' => 'externalMailOptout#apply', 'url' => '/extmail/optout', 'verb' => 'POST'],

        // Passwordless portal auth (spec §10.3) — public, dual-auth era safe
        ['name' => 'portalAuth#login', 'url' => '/portal/login', 'verb' => 'GET'],
        ['name' => 'portalAuth#sendOtp', 'url' => '/portal/auth/otp', 'verb' => 'POST'],
        ['name' => 'portalAuth#verifyOtp', 'url' => '/portal/auth/verify', 'verb' => 'POST'],
        ['name' => 'portalAuth#magic', 'url' => '/portal/auth/magic/{token}', 'verb' => 'GET'],
        ['name' => 'portalAuth#magicConsume', 'url' => '/portal/auth/magic/{token}', 'verb' => 'POST'],
        ['name' => 'portalAuth#signIn', 'url' => '/portal/sign-in', 'verb' => 'GET'],
        ['name' => 'portalAuth#revokeSession', 'url' => '/portal/sessions/{id}/revoke', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'portalAuth#revokeAllSessions', 'url' => '/portal/sessions/revoke-all', 'verb' => 'POST'],
        ['name' => 'portalAuth#resendMagic', 'url' => '/portal/auth/resend', 'verb' => 'POST'],
        // Companion client (guest device tokens, spec §10.7)
        ['name' => 'guestDevice#pair', 'url' => '/companion/api/v1/client/pair', 'verb' => 'POST'],
        ['name' => 'guestDevice#bootstrap', 'url' => '/companion/api/v1/client/bootstrap', 'verb' => 'GET'],
        ['name' => 'guestDevice#revoke', 'url' => '/companion/api/v1/client/revoke', 'verb' => 'POST'],

        // Identity administration + migration wizard (staff)
        ['name' => 'guestIdentity#store', 'url' => '/api/identities', 'verb' => 'POST'],
        ['name' => 'guestIdentity#update', 'url' => '/api/identities/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'guestIdentity#setStatus', 'url' => '/api/identities/{id}/status', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'guestIdentity#erase', 'url' => '/api/identities/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'guestIdentity#invite', 'url' => '/api/identities/{id}/invite', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'guestIdentity#grantProject', 'url' => '/api/identities/{id}/projects/{projectId}', 'verb' => 'POST', 'requirements' => ['id' => '\\d+', 'projectId' => '\\d+']],
        ['name' => 'guestIdentity#revokeProject', 'url' => '/api/identities/{id}/projects/{projectId}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+', 'projectId' => '\\d+']],
        ['name' => 'guestMigration#wizard', 'url' => '/guests/migration', 'verb' => 'GET'],
        ['name' => 'guestMigration#status', 'url' => '/api/guests/migration/status', 'verb' => 'GET'],
        ['name' => 'guestMigration#run', 'url' => '/api/guests/migration/run', 'verb' => 'POST'],
        ['name' => 'guestMigration#rollback', 'url' => '/api/guests/migration/rollback', 'verb' => 'POST'],
        ['name' => 'guestMigration#exempt', 'url' => '/api/guests/migration/exempt', 'verb' => 'POST'],
        ['name' => 'guestMigration#resolve', 'url' => '/api/guests/migration/resolve', 'verb' => 'POST'],
        ['name' => 'guestMigration#merge', 'url' => '/api/guests/migration/merge', 'verb' => 'POST'],
        ['name' => 'guestMigration#disableNc', 'url' => '/api/guests/migration/disable-nc', 'verb' => 'POST'],
        ['name' => 'guestMigration#setDoor', 'url' => '/api/guests/migration/door', 'verb' => 'POST'],
        ['name' => 'guestMigration#invite', 'url' => '/api/guests/{id}/invite', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],

        // Guest self-service routes (for guest users to manage their own account)
        ['name' => 'customerPortal#changePassword', 'url' => '/portal/change-password', 'verb' => 'GET'],
        ['name' => 'customerPortal#updatePassword', 'url' => '/portal/change-password', 'verb' => 'POST'],
        ['name' => 'customerPortal#emailPreferences', 'url' => '/portal/email-preferences', 'verb' => 'GET'],
        ['name' => 'customerPortal#requestAccountDeletion', 'url' => '/portal/account/delete-request', 'verb' => 'POST'],
        ['name' => 'customerPortal#setLanguage', 'url' => '/api/guest/language', 'verb' => 'POST'],
        ['name' => 'customerPortal#dismissPortalPrivacyNotice', 'url' => '/api/guest/portal-privacy-notice', 'verb' => 'POST'],

        // Template Management routes
        ['name' => 'template#index', 'url' => '/api/templates', 'verb' => 'GET'],
        ['name' => 'template#store', 'url' => '/api/templates', 'verb' => 'POST'],
        ['name' => 'template#update', 'url' => '/api/templates/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
        ['name' => 'template#delete', 'url' => '/api/templates/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'template#process', 'url' => '/api/templates/{id}/process', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],

        // Deletion analysis routes
        ['name' => 'deletion#analyzeTicket', 'url' => '/api/deletion/analyze/ticket/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'deletion#analyzeCustomer', 'url' => '/api/deletion/analyze/customer/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'deletion#analyzeProject', 'url' => '/api/deletion/analyze/project/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'deletion#analyzeKBArticle', 'url' => '/api/deletion/analyze/kb-article/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'deletion#analyzeGuestUser', 'url' => '/api/deletion/analyze/guest/{userId}', 'verb' => 'GET'],
        ['name' => 'deletion#analyzeKBCategory', 'url' => '/api/deletion/analyze/kb-category/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'deletion#analyzeTemplate', 'url' => '/api/deletion/analyze/template/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'deletion#analyzeAssignment', 'url' => '/api/deletion/analyze/assignment/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],

        // Translation loading route for JavaScript
        ['name' => 'page#getTranslations', 'url' => '/l10n/{locale}.json', 'verb' => 'GET'],

        // User email preferences (personal settings - current user only)
        ['name' => 'userPreferences#getEmailPreferences', 'url' => '/api/user/email-preferences', 'verb' => 'GET'],
        ['name' => 'userPreferences#saveEmailPreferences', 'url' => '/api/user/email-preferences', 'verb' => 'POST'],
        ['name' => 'userPreferences#dismissPortalPrivacyNotice', 'url' => '/api/user/portal-privacy-notice', 'verb' => 'POST'],

        // TKC2 mobile license (web settings — never gates browser staff/portal)
        ['name' => 'license#show', 'url' => '/api/license', 'verb' => 'GET'],
        ['name' => 'license#apply', 'url' => '/api/license', 'verb' => 'POST'],
        ['name' => 'license#remove', 'url' => '/api/license', 'verb' => 'DELETE'],
        ['name' => 'license#seats', 'url' => '/api/license/seats', 'verb' => 'GET'],
        ['name' => 'license#assignSeat', 'url' => '/api/license/seats', 'verb' => 'POST'],
        ['name' => 'license#removeSeat', 'url' => '/api/license/seats/{uid}', 'verb' => 'DELETE'],
        ['name' => 'license#removeSeatPost', 'url' => '/api/license/seats/remove', 'verb' => 'POST'],
        ['name' => 'license#searchUsers', 'url' => '/api/license/search-users', 'verb' => 'GET'],

        // Companion mobile API (S0) — Basic auth gated by ClientLicenseMiddleware
        ['name' => 'companion#bootstrap', 'url' => '/companion/api/v1/bootstrap', 'verb' => 'GET'],
        ['name' => 'companion#inbox', 'url' => '/companion/api/v1/inbox', 'verb' => 'GET'],
        ['name' => 'companion#filterOptions', 'url' => '/companion/api/v1/filter-options', 'verb' => 'GET'],
        ['name' => 'companion#queueCounts', 'url' => '/companion/api/v1/queue-counts', 'verb' => 'GET'],
        ['name' => 'companion#create', 'url' => '/companion/api/v1/tickets', 'verb' => 'POST'],
        ['name' => 'companion#bulkStatus', 'url' => '/companion/api/v1/tickets/bulk-status', 'verb' => 'POST'],
        ['name' => 'companion#show', 'url' => '/companion/api/v1/tickets/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#addComment', 'url' => '/companion/api/v1/tickets/{id}/comments', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#updateComment', 'url' => '/companion/api/v1/tickets/{id}/comments/{cid}/update', 'verb' => 'POST', 'requirements' => ['id' => '\\d+', 'cid' => '\\d+']],
        ['name' => 'companion#deleteComment', 'url' => '/companion/api/v1/tickets/{id}/comments/{cid}/delete', 'verb' => 'POST', 'requirements' => ['id' => '\\d+', 'cid' => '\\d+']],
        ['name' => 'companion#moveComments', 'url' => '/companion/api/v1/tickets/{id}/comments/move', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#moveTargets', 'url' => '/companion/api/v1/tickets/move-targets', 'verb' => 'GET'],
        ['name' => 'companion#changeStatus', 'url' => '/companion/api/v1/tickets/{id}/status', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#assign', 'url' => '/companion/api/v1/tickets/{id}/assign', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#assignableUsers', 'url' => '/companion/api/v1/tickets/{id}/assignable-users', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#assignableGroups', 'url' => '/companion/api/v1/tickets/{id}/assignable-groups', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#addCoAssignee', 'url' => '/companion/api/v1/tickets/{id}/co-assignees', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#removeCoAssignee', 'url' => '/companion/api/v1/tickets/{id}/co-assignees/{userId}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#assignTeam', 'url' => '/companion/api/v1/tickets/{id}/teams', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#claimTicket', 'url' => '/companion/api/v1/tickets/{id}/claim', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#watch', 'url' => '/companion/api/v1/tickets/{id}/watch', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#downloadAttachment', 'url' => '/companion/api/v1/tickets/{id}/attachments/{attachmentId}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+', 'attachmentId' => '\\d+']],
        ['name' => 'companion#uploadAttachment', 'url' => '/companion/api/v1/tickets/{id}/attachments', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#listFiles', 'url' => '/companion/api/v1/files/attachable', 'verb' => 'GET'],
        ['name' => 'companion#attachFromFiles', 'url' => '/companion/api/v1/tickets/{id}/attachments/from-files', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#kbSearch', 'url' => '/companion/api/v1/kb/search', 'verb' => 'GET'],
        ['name' => 'companion#kbArticle', 'url' => '/companion/api/v1/kb/articles/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'companion#pushRegister', 'url' => '/companion/api/v1/push/register', 'verb' => 'POST'],
        ['name' => 'companion#pushUnregister', 'url' => '/companion/api/v1/push/unregister', 'verb' => 'POST'],
        // TC-COMP-QUICKACT: canned replies — metadata list + server-side
        // variable processing (read-only; web admin stays the editor).
        ['name' => 'companion#timeCaptureList', 'url' => '/companion/api/v1/tickets/{id}/time-captures', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
        ['name' => 'companion#timeCaptureStart', 'url' => '/companion/api/v1/tickets/{id}/time-captures/start', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'companion#timeCaptureManual', 'url' => '/companion/api/v1/tickets/{id}/time-captures/manual', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'companion#timeCaptureAction', 'url' => '/companion/api/v1/time-captures/{captureId}/{captureAction}', 'verb' => 'POST', 'requirements' => ['captureId' => '\d+', 'captureAction' => 'pause|resume|stop|book|cancel|void|retry-sync']],
        ['name' => 'companion#timeCaptureCorrect', 'url' => '/companion/api/v1/time-captures/{captureId}', 'verb' => 'PATCH', 'requirements' => ['captureId' => '\d+']],
        ['name' => 'companion#timeCaptureProjectSearch', 'url' => '/companion/api/v1/projectcheck-projects/search', 'verb' => 'GET'],
        ['name' => 'companion#timeCaptureSetBillingProject', 'url' => '/companion/api/v1/tickets/{id}/billing-project', 'verb' => 'PUT', 'requirements' => ['id' => '\d+']],
        ['name' => 'companion#timeCaptureClearBillingProject', 'url' => '/companion/api/v1/tickets/{id}/billing-project', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],
        ['name' => 'companion#templates', 'url' => '/companion/api/v1/templates', 'verb' => 'GET'],
        ['name' => 'companion#processTemplate', 'url' => '/companion/api/v1/templates/{id}/process', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],

        // Agent (AI/MCP) surface. The manifest is readable by any valid
        // agent token OR a session user; token administration is session+CSRF
        // only — AgentAuthMiddleware denies agent credentials on these paths.
        ['name' => 'agent_manifest#show', 'url' => '/agent/v1/manifest', 'verb' => 'GET'],
        ['name' => 'agent_token#index', 'url' => '/agent/v1/tokens', 'verb' => 'GET'],
        ['name' => 'agent_token#mint', 'url' => '/agent/v1/tokens', 'verb' => 'POST'],
        ['name' => 'agent_token#audit', 'url' => '/agent/v1/audit', 'verb' => 'GET'],
        ['name' => 'agent_token#updatePolicy', 'url' => '/agent/v1/policy', 'verb' => 'POST'],
        ['name' => 'agent_token#revoke', 'url' => '/agent/v1/tokens/{id}/revoke', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'agent_token#rotate', 'url' => '/agent/v1/tokens/{id}/rotate', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'agent_webhook#index', 'url' => '/agent/v1/webhooks', 'verb' => 'GET'],
        ['name' => 'agent_webhook#create', 'url' => '/agent/v1/webhooks', 'verb' => 'POST'],
        ['name' => 'agent_webhook#delete', 'url' => '/agent/v1/webhooks/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
        ['name' => 'agent_webhook#test', 'url' => '/agent/v1/webhooks/{id}/test', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],

        // ── Config & data transfer (test → production) ──────────────────
        ['name' => 'transferApi#status', 'url' => '/api/admin/transfer/status', 'verb' => 'GET'],
        ['name' => 'transferApi#export', 'url' => '/api/admin/transfer/export', 'verb' => 'POST'],
        ['name' => 'transferApi#preview', 'url' => '/api/admin/transfer/preview', 'verb' => 'POST'],
        ['name' => 'transferApi#apply', 'url' => '/api/admin/transfer/apply', 'verb' => 'POST'],
        ['name' => 'transferApi#reconcile', 'url' => '/api/admin/transfer/reconcile', 'verb' => 'POST'],


        // Time capture routes (spec: ticket-timecapture-projectcheck-2026-12-04 §FM-06)
        ['name' => 'timeCapture#listCaptures', 'url' => '/api/tickets/{ticketId}/time-captures', 'verb' => 'GET', 'requirements' => ['ticketId' => '\d+']],
        ['name' => 'timeCapture#startCapture', 'url' => '/api/tickets/{ticketId}/time-captures/start', 'verb' => 'POST', 'requirements' => ['ticketId' => '\d+']],
        ['name' => 'timeCapture#createManual', 'url' => '/api/tickets/{ticketId}/time-captures/manual', 'verb' => 'POST', 'requirements' => ['ticketId' => '\d+']],
        ['name' => 'timeCapture#pauseCapture', 'url' => '/api/time-captures/{id}/pause', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#resumeCapture', 'url' => '/api/time-captures/{id}/resume', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#stopCapture', 'url' => '/api/time-captures/{id}/stop', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#bookCapture', 'url' => '/api/time-captures/{id}/book', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#correctCapture', 'url' => '/api/time-captures/{id}', 'verb' => 'PATCH', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#cancelCapture', 'url' => '/api/time-captures/{id}/cancel', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#voidCapture', 'url' => '/api/time-captures/{id}/void', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#retrySync', 'url' => '/api/time-captures/{id}/retry-sync', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'timeCapture#searchProjects', 'url' => '/api/projectcheck-projects/search', 'verb' => 'GET'],
        ['name' => 'timeCapture#setBillingProject', 'url' => '/api/tickets/{ticketId}/billing-project', 'verb' => 'PUT', 'requirements' => ['ticketId' => '\d+']],
        ['name' => 'timeCapture#clearBillingProject', 'url' => '/api/tickets/{ticketId}/billing-project', 'verb' => 'DELETE', 'requirements' => ['ticketId' => '\d+']],
    ],
];
