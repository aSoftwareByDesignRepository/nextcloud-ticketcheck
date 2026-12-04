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
        ['name' => 'requesterCompanion#show', 'url' => '/companion/api/v1/requester/tickets/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
        ['name' => 'requesterCompanion#reply', 'url' => '/companion/api/v1/requester/tickets/{id}/reply', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'requesterCompanion#download', 'url' => '/companion/api/v1/requester/tickets/{id}/attachments/{attachmentId}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+', 'attachmentId' => '\\d+']],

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
        ['name' => 'customerPortal#downloadAttachment', 'url' => '/portal/tickets/{id}/attachments/{attachmentId}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+', 'attachmentId' => '\\d+']],
        ['name' => 'customerPortal#checkRateLimitStatus', 'url' => '/portal/rate-limit/status', 'verb' => 'GET'],
        // Logout uses POST so it cannot be triggered via cross-site GET (logout-CSRF protection).
        ['name' => 'customerPortal#logout', 'url' => '/portal/logout', 'verb' => 'POST'],

        // Knowledge Base routes

        // Time capture routes (spec: ticket-timecapture-projectcheck-2026-12-04 §FM-06)
        ['name' => 'timecapture#listCaptures', 'url' => '/api/tickets/{ticketId}/time-captures', 'verb' => 'GET', 'requirements' => ['ticketId' => '\\d+']],
        ['name' => 'timecapture#startCapture', 'url' => '/api/tickets/{ticketId}/time-captures/start', 'verb' => 'POST', 'requirements' => ['ticketId' => '\\d+']],
        ['name' => 'timecapture#createManual', 'url' => '/api/tickets/{ticketId}/time-captures/manual', 'verb' => 'POST', 'requirements' => ['ticketId' => '\\d+']],
        ['name' => 'timecapture#pauseCapture', 'url' => '/api/time-captures/{id}/pause', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#resumeCapture', 'url' => '/api/time-captures/{id}/resume', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#stopCapture', 'url' => '/api/time-captures/{id}/stop', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#bookCapture', 'url' => '/api/time-captures/{id}/book', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#correctCapture', 'url' => '/api/time-captures/{id}', 'verb' => 'PATCH', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#cancelCapture', 'url' => '/api/time-captures/{id}/cancel', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#voidCapture', 'url' => '/api/time-captures/{id}/void', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#retrySync', 'url' => '/api/time-captures/{id}/retry-sync', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
        ['name' => 'timecapture#searchProjects', 'url' => '/api/projectcheck-projects/search', 'verb' => 'GET'],
        ['name' => 'timecapture#setBillingProject', 'url' => '/api/tickets/{ticketId}/billing-project', 'verb' => ['PUT', 'DELETE'], 'requirements' => ['ticketId' => '\\d+']],
    ],
];
