<?php
declare(strict_types=1);

// mailing/includes/tracking.php — Suivi des ouvertures et des clics des newsletters.
//   * Ouverture : pixel 1×1 (mailing/o.php?t=<jeton>) ajouté en bas du message.
//   * Clic      : chaque lien passe par mailing/c.php?t=<jeton>&l=<id>, l'adresse réelle est dans mailing_tracking_links.
// Tout est lié au jeton propre à chaque destinataire (mailing_recipients.token). Migration 017.

/** Le suivi est-il installé (migration 017) ? */
function mailing_tracking_ready(PDO $pdo): bool {
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (bool)$pdo->query("SHOW COLUMNS FROM mailing_recipients LIKE 'opened_at'")->fetchColumn()
               && (bool)$pdo->query("SHOW TABLES LIKE 'mailing_tracking_links'")->fetchColumn();
        } catch (Throwable) { $ok = false; }
    }
    return $ok;
}

/** Identifiant (créé si besoin) du lien suivi pour cette campagne ; null si l'adresse ne convient pas. */
function mailing_tracking_link_id(PDO $pdo, int $campaignId, string $url): ?int {
    static $cache = [];
    if (strlen($url) > 1000 || !preg_match('~^https?://~i', $url)) return null;
    $hash = md5($url);
    $key = $campaignId . ':' . $hash;
    if (isset($cache[$key])) return $cache[$key];
    $pdo->prepare("INSERT IGNORE INTO mailing_tracking_links (campaign_id, url, url_hash) VALUES (?, ?, ?)")->execute([$campaignId, $url, $hash]);
    $st = $pdo->prepare("SELECT id FROM mailing_tracking_links WHERE campaign_id = ? AND url_hash = ?");
    $st->execute([$campaignId, $hash]);
    $id = $st->fetchColumn();
    return $cache[$key] = ($id !== false ? (int)$id : null);
}

/**
 * Ajoute le suivi à un message HTML déjà rendu : liens réécrits (sauf désinscription) + pixel d'ouverture.
 * Le texte brut n'est pas suivi.
 */
function mailing_track_html(PDO $pdo, string $html, int $campaignId, string $token, string $siteUrl, string $unsubUrl): string {
    $base = rtrim($siteUrl, '/') . '/mailing/';
    $e = static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');

    $html = preg_replace_callback('~(<a\b[^>]*?\shref=")(https?://[^"]+)(")~i', static function (array $m) use ($pdo, $campaignId, $token, $base, $unsubUrl, $e): string {
        $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if ($url === $unsubUrl || str_contains($url, '/mailing/unsubscribe.php')) return $m[0];
        $id = mailing_tracking_link_id($pdo, $campaignId, $url);
        if ($id === null) return $m[0];
        return $m[1] . $e($base . 'c.php?t=' . $token . '&l=' . $id) . $m[3];
    }, $html) ?? $html;

    $pixel = '<img src="' . $e($base . 'o.php?t=' . $token) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;opacity:0;">';
    return str_contains($html, '</body>') ? str_replace('</body>', $pixel . '</body>', $html) : $html . $pixel;
}

/**
 * Chiffres d'une campagne.
 * @return array{sent:int,opened:int,clicked:int,opens:int,clicks:int,links:int,unsub:int}
 */
function mailing_campaign_stats(PDO $pdo, int $campaignId): array {
    $z = ['sent' => 0, 'opened' => 0, 'clicked' => 0, 'opens' => 0, 'clicks' => 0, 'links' => 0, 'unsub' => 0];
    if (!mailing_tracking_ready($pdo)) return $z;
    $st = $pdo->prepare("SELECT SUM(status = 'sent') AS sent, SUM(opened_at IS NOT NULL) AS opened, SUM(clicked_at IS NOT NULL) AS clicked,
            COALESCE(SUM(open_count), 0) AS opens, COALESCE(SUM(click_count), 0) AS clicks
        FROM mailing_recipients WHERE campaign_id = ?");
    $st->execute([$campaignId]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $z['sent'] = (int)($r['sent'] ?? 0); $z['opened'] = (int)($r['opened'] ?? 0); $z['clicked'] = (int)($r['clicked'] ?? 0);
    $z['opens'] = (int)($r['opens'] ?? 0); $z['clicks'] = (int)($r['clicks'] ?? 0);
    $l = $pdo->prepare("SELECT COUNT(*) FROM mailing_tracking_links WHERE campaign_id = ?");
    $l->execute([$campaignId]);
    $z['links'] = (int)$l->fetchColumn();
    try {
        $u = $pdo->prepare("SELECT COUNT(*) FROM mailing_suppressions WHERE campaign_id = ?");
        $u->execute([$campaignId]);
        $z['unsub'] = (int)$u->fetchColumn();
    } catch (Throwable) {}
    return $z;
}

/** Liens d'une campagne, du plus cliqué au moins cliqué. @return array<int,array{url:string,click_count:int}> */
function mailing_campaign_links(PDO $pdo, int $campaignId): array {
    if (!mailing_tracking_ready($pdo)) return [];
    $st = $pdo->prepare("SELECT url, click_count FROM mailing_tracking_links WHERE campaign_id = ? ORDER BY click_count DESC, id");
    $st->execute([$campaignId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Activité de chaque destinataire d'une campagne (les plus actifs d'abord). */
function mailing_campaign_activity(PDO $pdo, int $campaignId, int $limit = 300): array {
    if (!mailing_tracking_ready($pdo)) return [];
    $st = $pdo->prepare("SELECT email, name, status, opened_at, last_open_at, open_count, clicked_at, click_count
        FROM mailing_recipients WHERE campaign_id = ? AND status = 'sent'
        ORDER BY (clicked_at IS NOT NULL) DESC, (opened_at IS NOT NULL) DESC, click_count DESC, open_count DESC, email LIMIT " . max(1, $limit));
    $st->execute([$campaignId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Engagement par adresse sur les newsletters envoyées ces 12 derniers mois :
 * reçues, ouvertes, dernière ouverture. Seules les campagnes suivies comptent.
 * @param string[] $emails
 * @return array<string,array{recv:int,opened:int,last:?string}>
 */
function mailing_engagement(PDO $pdo, array $emails): array {
    $out = [];
    if (!$emails || !mailing_tracking_ready($pdo)) return $out;
    foreach (array_chunk(array_values(array_unique($emails)), 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare("SELECT r.email, COUNT(*) AS recv, SUM(r.opened_at IS NOT NULL) AS opened, MAX(r.last_open_at) AS last_open
            FROM mailing_recipients r
            WHERE r.status = 'sent' AND r.email IN ($in)
              AND r.sent_at >= (NOW() - INTERVAL 12 MONTH)
              AND (r.opened_at IS NOT NULL OR EXISTS (SELECT 1 FROM mailing_tracking_links l WHERE l.campaign_id = r.campaign_id))
            GROUP BY r.email");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['email']] = ['recv' => (int)$r['recv'], 'opened' => (int)$r['opened'], 'last' => $r['last_open']];
        }
    }
    return $out;
}

/** Pourcentage arrondi, « — » si pas de base. */
function mailing_pct(int $n, int $of): string {
    return $of > 0 ? (int)round($n / $of * 100) . ' %' : '—';
}
