<?php
/**
 * Announcements (FR-12, FR-46 to FR-48).
 *
 *   GET   /api/announcements          public: published only, pinned first, newest first.
 *                                     ?include_unpublished=1 (Personnel, Administrator) also lists withdrawn ones.
 *   POST  /api/announcements          Personnel, Administrator
 *   PATCH /api/announcements/{id}     Personnel, Administrator: edit, publish, or withdraw (is_published: false)
 *
 * Announcements are never deleted; withdrawing keeps the record (FR-47).
 */
declare(strict_types=1);

const ANNOUNCEMENT_EDITORS = [ROLE_PERSONNEL, ROLE_ADMIN];

function announcement_out(array $a): array
{
    return [
        'announcement_id' => (int) $a['announcement_id'],
        'title'           => $a['title'],
        'summary'         => $a['summary'],
        'content'         => $a['content'],
        'category'        => $a['category'],
        'is_pinned'       => (bool) $a['is_pinned'],
        'is_published'    => (bool) $a['is_published'],
        'date_posted'     => iso_dt($a['date_posted']),
        'posted_by_name'  => $a['posted_by_name'],
    ];
}

const ANNOUNCEMENT_SELECT = 'SELECT an.*, ua.display_name AS posted_by_name
                               FROM announcement an JOIN user_account ua ON ua.account_id = an.posted_by';

function find_announcement(int $id): array
{
    $a = db_one(ANNOUNCEMENT_SELECT . ' WHERE an.announcement_id = ?', [$id]);
    if ($a === null) {
        fail(404, 'announcement_not_found', 'Announcement not found.');
    }
    return $a;
}

/** GET /api/announcements?include_unpublished=1&page=&per_page= */
function announcements_index(array $args): array
{
    $all = query('include_unpublished') === '1';
    if ($all) {
        require_role(ANNOUNCEMENT_EDITORS);
    }
    [$page, $per, $offset] = pagination();
    $where = $all ? '1 = 1' : 'an.is_published = 1';
    $total = (int) db_one("SELECT COUNT(*) AS n FROM announcement an WHERE $where")['n'];
    $rows = db_all(ANNOUNCEMENT_SELECT . " WHERE $where ORDER BY an.is_pinned DESC, an.date_posted DESC, an.announcement_id DESC LIMIT $per OFFSET $offset");
    return paged(array_map('announcement_out', $rows), $page, $per, $total);
}

/** Validates announcement fields; with $partial only those present. */
function announcement_fields(Validator $v, array $data, bool $partial): array
{
    $out = [];
    $has = fn($f) => !$partial || array_key_exists($f, $data);
    if ($has('title')) {
        $out['title'] = $v->string('title', 120);
    }
    if ($has('content')) {
        $out['content'] = $v->string('content', 10000);
    }
    if (array_key_exists('summary', $data)) {
        $out['summary'] = $v->string('summary', 255, required: false);
    }
    if (array_key_exists('category', $data) || !$partial) {
        $out['category'] = $v->string('category', 30, required: false) ?? 'General';
    }
    if (array_key_exists('is_pinned', $data) || !$partial) {
        $out['is_pinned'] = $v->bool('is_pinned') ? 1 : 0;
    }
    if (array_key_exists('is_published', $data) || !$partial) {
        $out['is_published'] = $v->bool('is_published', true) ? 1 : 0;
    }
    return $out;
}

/** POST /api/announcements  { title, content, summary?, category?, is_pinned?, is_published? (default true) } */
function announcements_store(array $args): Response
{
    $accountId = require_role(ANNOUNCEMENT_EDITORS);
    $data = request_body();
    $v = new Validator($data);
    $fields = announcement_fields($v, $data, partial: false);
    $v->check();
    $fields['posted_by'] = $accountId;

    $cols = implode(', ', array_keys($fields));
    $marks = implode(', ', array_fill(0, count($fields), '?'));
    $id = db_transaction(function () use ($cols, $marks, $fields, $accountId) {
        db_run("INSERT INTO announcement ($cols) VALUES ($marks)", array_values($fields));
        $id = (int) db()->lastInsertId();
        audit($accountId, 'POST_ANNOUNCEMENT', 'announcement', $id, $fields['title']);
        return $id;
    });
    return new Response(201, announcement_out(find_announcement($id)));
}

/** PATCH /api/announcements/{id}  any field; { is_published: false } withdraws it. */
function announcements_update(array $args): array
{
    $accountId = require_role(ANNOUNCEMENT_EDITORS);
    $a = find_announcement($args['id']);
    $data = request_body();
    $v = new Validator($data);
    $fields = announcement_fields($v, $data, partial: true);
    $v->check();

    $changed = array_filter($fields, fn($value, $col) => (string) $value !== (string) $a[$col], ARRAY_FILTER_USE_BOTH);
    if ($changed) {
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($changed)));
        $action = match ($changed['is_published'] ?? null) {
            0       => 'WITHDRAW_ANNOUNCEMENT',
            1       => 'PUBLISH_ANNOUNCEMENT',
            default => 'UPDATE_ANNOUNCEMENT',
        };
        db_transaction(function () use ($set, $changed, $a, $accountId, $action) {
            db_run("UPDATE announcement SET $set WHERE announcement_id = ?", [...array_values($changed), $a['announcement_id']]);
            audit($accountId, $action, 'announcement', (int) $a['announcement_id'], $a['title']);
        });
    }
    return announcement_out(find_announcement($args['id']));
}
