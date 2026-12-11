<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Inbox Glance: reads a person's UNREAD Upwork conversations (read-only) and tells their phone when something changes.
 *
 * The server owns the Upwork sign-in (one owner, so refresh tokens never fight each other). The phone only holds a
 * private device key; it asks this server for the list and receives a silent "refresh" push when the list changes,
 * which also happens when a message is read, so read messages drop off the widget.
 *
 * Upwork's GraphQL docs could not be read when this was written, so the exact message field names are not verified.
 * The query asks for likely fields and drops any that Upwork reports as undefined (pure helpers below, tested alone).
 *
 * AGENCY INBOXES: Upwork runs a request "as" an organisation when it carries the X-Upwork-API-TenantId header. The
 * person's organisations are discovered once (and every 6 hours), each inbox is read separately, and every row is
 * tagged with the inbox it came from (`org`, `org_id`, `agency`). Anything that goes wrong there falls back to the plain
 * single-inbox read, so the personal widget never gets worse than before.
 */
class UpworkWidget
{
    public const TABLE = 'upwork_widget_devices';

    public static function ready(): bool
    {
        return (bool) config('upwork_widget.enabled')
            && config('upwork_widget.client_id')
            && config('upwork_widget.client_secret')
            && Schema::hasTable(self::TABLE);
    }

    // ---- pure helpers (no framework needed) ---------------------------------------------------------------------

    public static function listSelection(): array
    {
        $room = [
            'id' => true, 'roomName' => true, 'topic' => true, 'numUnread' => true, 'unreadCount' => true, 'lastReadTime' => true,
            'latestStory' => [
                'id' => true, 'message' => true, 'text' => true, 'createdDateTime' => true, 'createdAt' => true,
                'user' => ['id' => true, 'name' => true],
                'author' => ['name' => true],
            ],
        ];

        return ['totalCount' => true, 'edges' => ['node' => $room], 'nodes' => $room];
    }

    /** Argument sets to try, best first. */
    public static function argVariants(): array
    {
        return [
            '(filter: { unread_eq: true }, pagination: { first: 25 })',
            '(filter: { unread_eq: true })',
            '(pagination: { first: 50 })',
            '',
        ];
    }

    public static function printSelection(array $sel, int $indent = 2): string
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];
        foreach ($sel as $k => $v) {
            $lines[] = $v === true ? $pad . $k : $pad . $k . " {\n" . self::printSelection($v, $indent + 2) . "\n" . $pad . '}';
        }

        return implode("\n", $lines);
    }

    public static function buildQuery(array $sel, string $args): string
    {
        return "query InboxGlance {\n  roomList{$args} {\n" . self::printSelection($sel, 4) . "\n  }\n}";
    }

    /** Remove the field at $path (relative to roomList) and any parent left empty. True if something changed. */
    public static function prune(array &$sel, array $path): bool
    {
        if (!$path) {
            return false;
        }
        $head = array_shift($path);
        if (!array_key_exists($head, $sel)) {
            return false;
        }
        if (!$path) {
            unset($sel[$head]);

            return true;
        }
        if ($sel[$head] === true) {
            return false;
        }
        $changed = self::prune($sel[$head], $path);
        if ($changed && !$sel[$head]) {
            unset($sel[$head]);
        }

        return $changed;
    }

    /**
     * "FieldUndefined@[roomList/edges/node/foo]" -> ['edges','node','foo'] ; [] = the root field itself ; null = not that kind
     * of error. "SubselectionRequired/NotAllowed" (we guessed a field's shape wrong) is handled the same way: drop the field.
     */
    public static function undefinedPath(string $message, string $root = 'roomList'): ?array
    {
        if (!preg_match('/(?:FieldUndefined|SubselectionRequired|SubselectionNotAllowed)@\[([^\]]+)\]/', $message, $m)) {
            return null;
        }
        $parts = array_values(array_filter(explode('/', $m[1]), fn ($p) => $p !== ''));

        return ($parts[0] ?? '') === $root ? array_slice($parts, 1) : null;
    }

    public static function parseTime($v): int
    {
        if (is_int($v) || is_float($v) || (is_string($v) && ctype_digit($v))) {
            $n = (int) $v;

            return $n < 100000000000 ? $n * 1000 : $n;
        }
        if (is_string($v) && $v !== '') {
            $t = strtotime($v);

            return $t ? $t * 1000 : 0;
        }

        return 0;
    }

    public static function cleanPreview(string $text, int $max = 140): string
    {
        $t = preg_replace('/<(br|\/p|\/div)\s*\/?>/i', ' ', $text);
        $t = preg_replace('/<[^>]*>/', '', (string) $t);
        $t = preg_replace('~https?://\S+~', 'link', (string) $t);
        $t = trim((string) preg_replace('/\s+/u', ' ', (string) $t));

        return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
    }

    /**
     * Unread conversations only, newest first. `$tag` (org_id, org, agency) is copied onto every row so the phone can tell
     * which inbox a conversation belongs to.
     */
    public static function toUnreadList($list, bool $assumedUnread, array $tag = []): array
    {
        if (!is_array($list)) {
            return [];
        }
        $nodes = [];
        foreach (($list['edges'] ?? []) as $e) {
            if (is_array($e) && is_array($e['node'] ?? null)) {
                $nodes[] = $e['node'];
            }
        }
        foreach (($list['nodes'] ?? []) as $n) {
            if (is_array($n)) {
                $nodes[] = $n;
            }
        }
        $seen = [];
        $out = [];
        foreach ($nodes as $node) {
            $id = trim((string) ($node['id'] ?? ''));
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $story = is_array($node['latestStory'] ?? null) ? $node['latestStory'] : [];
            $user = is_array($story['user'] ?? null) ? $story['user'] : (is_array($story['author'] ?? null) ? $story['author'] : []);
            $sender = trim((string) ($user['name'] ?? ''));
            $storyAt = self::parseTime($story['createdDateTime'] ?? $story['createdAt'] ?? null);
            $unread = $node['numUnread'] ?? $node['unreadCount'] ?? null;
            if ($unread === null) {
                // No unread counter from Upwork. If the list was already filtered to unread rooms, trust that; otherwise
                // a room is unread when its latest message is newer than the time it was last read.
                $lastRead = self::parseTime($node['lastReadTime'] ?? null);
                $unread = $assumedUnread ? 1 : (($lastRead > 0 && $storyAt > 0 && $storyAt > $lastRead) ? 1 : 0);
            }
            $unread = is_numeric($unread) ? (int) $unread : 0;
            if ($unread <= 0) {
                continue;
            }
            $seen[$id] = true;
            $out[] = [
                'id' => $id,
                'title' => trim((string) ($node['roomName'] ?? '')) ?: (trim((string) ($node['topic'] ?? '')) ?: ($sender ?: 'Conversation')),
                'sender' => $sender,
                'preview' => self::cleanPreview((string) ($story['message'] ?? $story['text'] ?? '')),
                'unread' => $unread,
                'at' => $storyAt,
            ] + $tag;
        }
        usort($out, fn ($a, $b) => $b['at'] <=> $a['at']);

        return array_slice($out, 0, 20);
    }

    /** Fingerprint of what the widget would show. Changes when a message arrives OR is read. */
    public static function fingerprint(string $status, array $list): string
    {
        return sha1(json_encode([$status, array_map(fn ($c) => [$c['id'], $c['unread'], $c['at'], $c['org_id'] ?? '', !empty($c['agency'])], $list)]));
    }

    // ---- Upwork sign-in -------------------------------------------------------------------------------------------

    /** Swap a one-time code (or a refresh token) for tokens. Secret never leaves the server. */
    public static function tokenRequest(array $form): array
    {
        try {
            $res = Http::asForm()->acceptJson()->timeout(20)->post(config('upwork_widget.token_url'), $form + [
                'client_id' => config('upwork_widget.client_id'),
                'client_secret' => config('upwork_widget.client_secret'),
            ]);
        } catch (ConnectionException $e) {
            throw new UpworkWidgetException('network', 'Could not reach Upwork.');
        }
        $j = $res->json();
        if (!$res->successful() || empty($j['access_token'])) {
            // Never pass Upwork's raw body on: errors can echo credentials.
            throw new UpworkWidgetException($res->status() === 400 || $res->status() === 401 ? 'auth' : 'api', 'Upwork did not accept the sign-in.');
        }

        return [
            'access_token' => $j['access_token'],
            'refresh_token' => $j['refresh_token'] ?? null,
            'expires_in' => (int) ($j['expires_in'] ?? 3600),
        ];
    }

    public static function exchangeCode(string $code): array
    {
        return self::tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => config('upwork_widget.redirect_uri')]);
    }

    private static function storeTokens(object $dev, array $t): void
    {
        $update = [
            'access_token' => Crypt::encryptString($t['access_token']),
            'token_expires_at' => now()->addSeconds($t['expires_in']),
            'updated_at' => now(),
        ];
        if (!empty($t['refresh_token'])) {
            $update['refresh_token'] = Crypt::encryptString($t['refresh_token']);
        }
        DB::table(self::TABLE)->where('id', $dev->id)->update($update);

        // A poll now makes several calls with the same $dev: keep it current so a second call never refreshes again
        // with the refresh token that was just used up.
        $dev->access_token = $update['access_token'];
        $dev->token_expires_at = $update['token_expires_at']->toDateTimeString();
        if (isset($update['refresh_token'])) {
            $dev->refresh_token = $update['refresh_token'];
        }
    }

    private static function freshAccessToken(object $dev, bool $force = false): string
    {
        $expires = $dev->token_expires_at ? strtotime($dev->token_expires_at) : 0;
        if (!$force && $dev->access_token && $expires - time() > 60) {
            return Crypt::decryptString($dev->access_token);
        }
        if (!$dev->refresh_token) {
            throw new UpworkWidgetException('auth', 'Sign-in expired.');
        }
        $t = self::tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => Crypt::decryptString($dev->refresh_token)]);
        self::storeTokens($dev, $t);

        return $t['access_token'];
    }

    // ---- reading the inbox -----------------------------------------------------------------------------------------

    /**
     * One read-only query for rooms with unread messages. Learns Upwork's real field names on the way.
     * `$tenant` runs the query as that organisation (agency); `$token` is shared by every call of one poll.
     */
    public static function fetchUnread(object $dev, array &$shape, ?string $tenant = null, ?string &$token = null, array $tag = []): array
    {
        if ($token === null) {
            $token = self::freshAccessToken($dev);
        }
        $refreshed = false;
        $variants = self::argVariants();
        $shape['sel'] = $shape['sel'] ?? self::listSelection();
        $shape['arg'] = (int) ($shape['arg'] ?? 0);

        for ($attempt = 0; $attempt < 16; $attempt++) {
            try {
                $req = Http::withToken($token)->acceptJson()->timeout(20);
                if ($tenant) {
                    $req = $req->withHeaders(['X-Upwork-API-TenantId' => $tenant]);
                }
                $res = $req->post(config('upwork_widget.graphql_url'), [
                    'query' => self::buildQuery($shape['sel'], $variants[$shape['arg']]),
                ]);
            } catch (ConnectionException $e) {
                throw new UpworkWidgetException('network', 'No connection to Upwork.');
            }
            $status = $res->status();
            $errors = (array) ($res->json('errors') ?? []);
            $list = $res->json('data.roomList');

            if ($status === 401 && !$refreshed) {
                $refreshed = true;
                $token = self::freshAccessToken($dev, true);
                continue;
            }
            if ($status === 401) {
                throw new UpworkWidgetException('auth', 'Sign-in expired.');
            }
            if ($status === 429) {
                throw new UpworkWidgetException('api', 'Upwork asked to slow down.');
            }
            if ($list !== null && $status < 400) {
                return self::toUnreadList($list, $shape['arg'] <= 1, $tag);
            }

            // 1) a field Upwork does not have: drop it and ask again
            $changed = false;
            foreach ($errors as $e) {
                $path = self::undefinedPath((string) ($e['message'] ?? ''));
                if ($path === []) {
                    throw new UpworkWidgetException('scope', 'Messages are not available to this API key.');
                }
                if ($path !== null && self::prune($shape['sel'], $path)) {
                    $changed = true;
                }
            }
            if ($changed) {
                if (!isset($shape['sel']['edges']) && !isset($shape['sel']['nodes'])) {
                    throw new UpworkWidgetException('api', 'Could not understand the Upwork messages reply.');
                }
                continue;
            }

            // 2) permission problems
            $all = strtolower(implode(' ', array_map(fn ($e) => (string) ($e['message'] ?? ''), $errors)));
            if ($status === 403 || preg_match('/forbidden|not authorized|permission|scope|access denied|insufficient/', $all)) {
                throw new UpworkWidgetException('scope', 'This API key is not allowed to read messages.');
            }
            if (preg_match('/unauthenticated|invalid.*token|expired.*token|token.*expired/', $all)) {
                if (!$refreshed) {
                    $refreshed = true;
                    $token = self::freshAccessToken($dev, true);
                    continue;
                }
                throw new UpworkWidgetException('auth', 'Sign-in expired.');
            }

            // 3) the arguments are probably not what this schema expects: next set
            if ($shape['arg'] < count($variants) - 1) {
                $shape['arg']++;
                continue;
            }
            throw new UpworkWidgetException('api', mb_substr((string) ($errors[0]['message'] ?? "Upwork replied with status {$status}."), 0, 200));
        }
        throw new UpworkWidgetException('api', 'Could not find a message query that Upwork accepts.');
    }

    // ---- organisations / agency inboxes -----------------------------------------------------------------------------

    public const MODES = ['personal', 'agency', 'hidden'];

    /** Upwork's organisation list. Field names beyond id + title are guesses and are dropped if Upwork does not know them. */
    public static function orgSelection(): array
    {
        return ['items' => ['organizationId' => true, 'title' => true, 'type' => true, 'organizationType' => true, 'isPersonal' => true, 'isAgency' => true]];
    }

    public static function buildOrgQuery(array $sel): string
    {
        return "query InboxGlanceOrgs {\n  companySelector {\n" . self::printSelection($sel, 4) . "\n  }\n}";
    }

    /** 'agency' | 'personal' when Upwork says so itself, else null (decided by the default rule / the person's choice). */
    public static function orgKind(array $item): ?string
    {
        if (isset($item['isAgency']) && is_bool($item['isAgency'])) {
            return $item['isAgency'] ? 'agency' : 'personal';
        }
        if (isset($item['isPersonal']) && is_bool($item['isPersonal'])) {
            return $item['isPersonal'] ? 'personal' : 'agency';
        }
        foreach (['type', 'organizationType'] as $k) {
            $v = $item[$k] ?? null;
            if (is_string($v) && $v !== '') {
                if (preg_match('/agenc/i', $v)) {
                    return 'agency';
                }
                if (preg_match('/person|individual|freelanc/i', $v)) {
                    return 'personal';
                }
            }
        }

        return null;
    }

    /** data.companySelector -> [['id','title','kind'], ...] (unique ids, order kept). */
    public static function parseOrgs($data): array
    {
        $items = [];
        if (is_array($data)) {
            $items = isset($data['items']) && is_array($data['items']) ? $data['items'] : $data;
        }
        $out = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['organizationId'] ?? $item['id'] ?? ''));
            if ($id === '' || isset($seen[$id]) || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $id)) {
                continue;
            }
            $seen[$id] = true;
            $out[] = ['id' => $id, 'title' => mb_substr(trim((string) ($item['title'] ?? '')) ?: 'Organization', 0, 80), 'kind' => self::orgKind($item)];
        }

        return array_slice($out, 0, 20);
    }

    /**
     * What each inbox is for this person: the person's own choice, else what Upwork says, else the first organisation is
     * personal and any others are agencies. Returns [orgId => 'personal'|'agency'|'hidden'].
     */
    public static function effectiveModes(array $orgs, array $prefs): array
    {
        $out = [];
        foreach (array_values($orgs) as $i => $o) {
            $pref = $prefs[$o['id']] ?? 'auto';
            if (in_array($pref, self::MODES, true)) {
                $out[$o['id']] = $pref;
            } elseif (!empty($o['kind'])) {
                $out[$o['id']] = $o['kind'];
            } else {
                $out[$o['id']] = $i === 0 ? 'personal' : 'agency';
            }
        }

        return $out;
    }

    /**
     * Learn which organisations (agencies) this person belongs to. Cheap and polite: at most every 6 hours (every 30 minutes
     * while it keeps failing). A failure is only remembered (shown in "Check connection"); it never breaks the personal inbox.
     */
    private static function discoverOrgs(object $dev, array &$shape, string &$token): void
    {
        $now = time();
        $have = !empty($shape['orgs']);
        if ($have ? ($now - (int) ($shape['orgs_at'] ?? 0) < 21600) : ($now - (int) ($shape['orgs_try'] ?? 0) < 1800)) {
            return;
        }
        $shape['orgs_try'] = $now;
        $sel = $shape['org_sel'] ?? self::orgSelection();
        $refreshed = false;

        for ($i = 0; $i < 8; $i++) {
            try {
                $res = Http::withToken($token)->acceptJson()->timeout(20)->post(config('upwork_widget.graphql_url'), [
                    'query' => self::buildOrgQuery($sel),
                ]);
            } catch (ConnectionException $e) {
                $shape['orgs_error'] = 'No connection to Upwork.';

                return;
            }
            if ($res->status() === 401 && !$refreshed) {
                $refreshed = true;
                $token = self::freshAccessToken($dev, true);
                continue;
            }
            $errors = (array) ($res->json('errors') ?? []);
            $data = $res->json('data.companySelector');
            if ($data !== null && $res->status() < 400) {
                $found = self::parseOrgs($data);
                if ($found) {
                    $shape['orgs'] = $found;
                    $shape['orgs_at'] = $now;
                    $shape['org_sel'] = $sel;
                    unset($shape['orgs_error']);
                } else {
                    $shape['orgs_error'] = 'Upwork returned no organisations.';
                }

                return;
            }

            $changed = false;
            foreach ($errors as $e) {
                $path = self::undefinedPath((string) ($e['message'] ?? ''), 'companySelector');
                if ($path === []) {
                    $shape['orgs_error'] = 'Upwork does not offer the organisation list to this key.';

                    return;
                }
                if ($path !== null && self::prune($sel, $path)) {
                    $changed = true;
                }
            }
            if ($changed && isset($sel['items']['organizationId'])) {
                continue;
            }
            $shape['orgs_error'] = mb_substr((string) ($errors[0]['message'] ?? "Upwork replied with status {$res->status()}."), 0, 160);

            return;
        }
        $shape['orgs_error'] = 'Could not find an organisation query that Upwork accepts.';
    }

    /** Last list this phone was given (decrypted), used to keep an inbox's rows when its refresh hiccups. */
    public static function currentList(object $dev): array
    {
        if (!$dev->unread) {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($dev->unread), true) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The whole unread list: the personal inbox plus every agency inbox the person did not hide, newest first, each row
     * tagged with its inbox. Falls back to the plain single-inbox read whenever the organisation route does not work.
     */
    public static function fetchAll(object $dev, array &$shape, array $previous = []): array
    {
        $token = self::freshAccessToken($dev);

        try {
            if ((int) ($shape['orgs_off_until'] ?? 0) <= time()) {
                self::discoverOrgs($dev, $shape, $token);
            }
        } catch (UpworkWidgetException $e) {
            if ($e->kind === 'auth') {
                throw $e;
            }
            $shape['orgs_error'] = mb_substr($e->getMessage(), 0, 160);
        } catch (\Throwable $e) {
            $shape['orgs_error'] = 'Organisation lookup failed.';
        }

        $orgs = (int) ($shape['orgs_off_until'] ?? 0) > time() ? [] : (array) ($shape['orgs'] ?? []);
        if (!$orgs) {
            return self::fetchUnread($dev, $shape, null, $token);
        }

        $modes = self::effectiveModes($orgs, (array) ($shape['prefs'] ?? []));
        $parts = [];
        $ok = 0;
        $errs = [];
        $lastError = null;
        foreach ($orgs as $o) {
            $mode = $modes[$o['id']] ?? 'personal';
            if ($mode === 'hidden') {
                continue;
            }
            $tag = ['org_id' => $o['id'], 'org' => $o['title'], 'agency' => $mode === 'agency'];
            try {
                $parts[] = [$mode, self::fetchUnread($dev, $shape, $o['id'], $token, $tag)];
                $ok++;
            } catch (UpworkWidgetException $e) {
                if ($e->kind === 'auth') {
                    throw $e;
                }
                $lastError = $e;
                $errs[$o['id']] = mb_substr($e->getMessage(), 0, 120);
                // keep this inbox's rows from last time so a hiccup does not make them vanish
                $parts[] = [$mode, array_values(array_filter($previous, fn ($c) => (string) ($c['org_id'] ?? '') === (string) $o['id']))];
            }
        }

        if ($errs) {
            $shape['org_errors'] = $errs;
        } else {
            unset($shape['org_errors']);
        }

        if (!$parts) {
            return []; // every inbox is hidden: nothing to show
        }

        if ($ok === 0) {
            // The organisation header was not accepted (or every inbox failed): read the plain inbox like before, and stop
            // trying the organisation route for a while if this keeps happening.
            $shape['org_fail'] = (int) ($shape['org_fail'] ?? 0) + 1;
            if ($shape['org_fail'] >= 3) {
                $shape['orgs_off_until'] = time() + 21600;
                $shape['org_fail'] = 0;
            }
            try {
                return self::fetchUnread($dev, $shape, null, $token);
            } catch (UpworkWidgetException $e) {
                throw $lastError ?? $e;
            }
        }
        $shape['org_fail'] = 0;

        // personal first, so a conversation that appears in both inboxes keeps its personal tag
        usort($parts, fn ($a, $b) => ($a[0] === 'agency') <=> ($b[0] === 'agency'));
        $seen = [];
        $all = [];
        foreach ($parts as [, $list]) {
            foreach ($list as $c) {
                if (isset($seen[$c['id']])) {
                    continue;
                }
                $seen[$c['id']] = true;
                $all[] = $c;
            }
        }
        usort($all, fn ($a, $b) => $b['at'] <=> $a['at']);

        return array_slice($all, 0, 30);
    }

    /** The person's choice for one inbox: personal | agency | hidden | auto (let the app decide). Unknown ids are ignored. */
    public static function setOrgModes(object $dev, array $choices): void
    {
        $shape = json_decode((string) $dev->shape, true) ?: [];
        $known = array_column((array) ($shape['orgs'] ?? []), 'id');
        $prefs = (array) ($shape['prefs'] ?? []);
        foreach ($choices as $id => $mode) {
            $id = (string) $id;
            if (!in_array($id, $known, true)) {
                continue;
            }
            if (in_array($mode, self::MODES, true)) {
                $prefs[$id] = $mode;
            } else {
                unset($prefs[$id]);
            }
        }
        $shape['prefs'] = $prefs;
        DB::table(self::TABLE)->where('id', $dev->id)->update(['shape' => json_encode($shape), 'updated_at' => now()]);
        $dev->shape = json_encode($shape);
    }

    // ---- push health ---------------------------------------------------------------------------------------------------

    private static function pushKey(int $id): string
    {
        return 'upwork_widget_push_' . $id;
    }

    private static function notePush(int $id, array $r): void
    {
        try {
            $prev = Cache::get(self::pushKey($id), []);
            $now = time();
            Cache::put(self::pushKey($id), [
                'last_at' => $now,
                'last_ok' => (bool) $r['ok'],
                'last_error' => $r['ok'] ? null : (string) $r['error'],
                'ok_at' => $r['ok'] ? $now : ($prev['ok_at'] ?? null),
            ], now()->addDays(14));
        } catch (\Throwable $e) {
            // diagnostics only
        }
    }

    /** What "Check connection" shows about push: is this phone registered, and how did the last push go. */
    public static function pushStatus(object $dev): array
    {
        $note = [];
        try {
            $note = (array) Cache::get(self::pushKey((int) $dev->id), []);
        } catch (\Throwable $e) {
            // diagnostics only
        }
        $keyFile = (string) config('upwork_widget.firebase_key');

        return [
            'registered' => (bool) $dev->fcm_token,
            'own_key' => is_file($keyFile),
            'last_at' => ($note['last_at'] ?? null) ? (int) $note['last_at'] * 1000 : null,
            'last_ok' => $note['last_ok'] ?? null,
            'last_error' => $note['last_error'] ?? null,
            'ok_at' => ($note['ok_at'] ?? null) ? (int) $note['ok_at'] * 1000 : null,
        ];
    }

    /** Send the silent "refresh" push and remember how it went. Never throws. */
    public static function pushRefresh(object $dev, array $extra = []): array
    {
        $keyFile = (string) config('upwork_widget.firebase_key');
        $own = is_file($keyFile);
        $r = app(FcmService::class)->sendDataDetailed($dev->fcm_token, ['t' => 'refresh'] + $extra, $own ? $keyFile : null);
        if (!$r['ok'] && !$own && $r['error']) {
            $r['error'] = mb_substr($r['error'] . ' (storage/firebase/upwork-widget-firebase-key.json is missing on the server, so the portal key was used)', 0, 300);
        }
        self::notePush((int) $dev->id, $r);
        if ($r['unregistered']) {
            // Firebase says this address is gone: forget it, the app registers a fresh one the next time it opens.
            DB::table(self::TABLE)->where('id', $dev->id)->update(['fcm_token' => null, 'updated_at' => now()]);
        }

        return $r;
    }

    // ---- polling + push ---------------------------------------------------------------------------------------------

    /**
     * Check one phone's inbox, store the result, and push a silent "refresh" if what the widget shows has changed
     * (a new message, or one that was read). Returns true when it changed.
     */
    public static function poll(object $dev): bool
    {
        $shape = json_decode((string) $dev->shape, true) ?: [];
        $status = 'active';
        $error = null;
        $list = null;
        $fail = (int) $dev->fail_count;

        try {
            $list = self::fetchAll($dev, $shape, self::currentList($dev));
            $fail = 0;
        } catch (UpworkWidgetException $e) {
            $error = $e->getMessage();
            if ($e->kind === 'auth') {
                $status = 'auth_failed';
            } elseif ($e->kind === 'scope') {
                $status = 'scope_blocked';
            } else {
                $status = $dev->status; // a hiccup is not a state change
                $fail++;
            }
        } catch (\Throwable $e) {
            $error = 'Unexpected error.';
            $status = $dev->status;
            $fail++;
            \Log::warning('Upwork widget poll failed: ' . $e->getMessage());
        }

        $update = [
            'status' => $status,
            'shape' => json_encode($shape),
            'last_polled_at' => now(),
            'last_error' => $error ? mb_substr($error, 0, 250) : null,
            'fail_count' => min($fail, 60000),
            'updated_at' => now(),
        ];

        // Only a clear answer (a list, or a sign-in/permission verdict) can change what the widget shows.
        $decisive = $list !== null || in_array($status, ['auth_failed', 'scope_blocked'], true);
        $changed = false;
        if ($decisive) {
            $shown = $list ?? [];
            $hash = self::fingerprint($status, $shown);
            $changed = $hash !== $dev->state_hash;
            $update['state_hash'] = $hash;
            if ($list !== null) {
                $update['unread'] = Crypt::encryptString(json_encode($list));
            } elseif ($status !== 'active') {
                $update['unread'] = null;
            }
            if ($changed) {
                $update['last_changed_at'] = now();
            }
        }
        DB::table(self::TABLE)->where('id', $dev->id)->update($update);

        if ($changed && $dev->enabled) {
            // Even with no registered phone this records "not registered", which "Check connection" then shows.
            self::pushRefresh($dev);
        }

        return $changed;
    }

    /** What the phone receives. */
    public static function present(object $dev): array
    {
        $list = self::currentList($dev);
        $shape = json_decode((string) $dev->shape, true) ?: [];
        $orgs = (array) ($shape['orgs'] ?? []);
        $prefs = (array) ($shape['prefs'] ?? []);
        $modes = self::effectiveModes($orgs, $prefs);

        return [
            'status' => $dev->status,
            'enabled' => (bool) $dev->enabled,
            'fetched_at' => $dev->last_polled_at ? strtotime($dev->last_polled_at) * 1000 : 0,
            'error' => $dev->last_error,
            'total' => count($list),
            'conversations' => $list,
            // additive: older phone builds ignore everything below
            'orgs' => array_map(fn ($o) => [
                'id' => $o['id'],
                'title' => $o['title'],
                'mode' => $modes[$o['id']] ?? 'personal',
                'choice' => in_array($prefs[$o['id']] ?? null, self::MODES, true) ? $prefs[$o['id']] : 'auto',
            ], $orgs),
            'orgs_note' => $shape['orgs_error'] ?? null,
            'org_errors' => $shape['org_errors'] ?? null,
            'push' => self::pushStatus($dev),
        ];
    }
}
