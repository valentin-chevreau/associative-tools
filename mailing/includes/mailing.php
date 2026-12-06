<?php
declare(strict_types=1);

/**
 * mailing/includes/mailing.php — Cœur du module Mailing (newsletters).
 *
 * - Les listes de diffusion ne sont jamais ressaisies : elles sont calculées à la demande à partir des
 *   données existantes (planning, adhésions, dons, prospection).
 * - Une campagne lancée fige sa liste de destinataires (mailing_recipients), puis le cron
 *   (mailing/cron/send_queue.php) les envoie par petits lots.
 * - Chaque message porte un lien de désinscription personnel ; les désinscrits sont exclus de tout envoi.
 */

require_once dirname(__DIR__, 2) . '/shared/mailer.php';
require_once __DIR__ . '/blocks.php';

/** Nombre de messages envoyés à chaque passage du cron (1 passage par minute conseillé). */
const MAILING_BATCH_SIZE = 20;
/** Nombre maximal de tentatives d'envoi par destinataire. */
const MAILING_MAX_ATTEMPTS = 3;

/** Listes calculées depuis les données de la suite. @return array<string,array{label:string,desc:string,source:string}> */
function mailing_builtin_audiences(): array {
    return [
        'benevoles' => ['label' => 'Bénévoles du planning', 'desc' => 'Utilisateurs actifs du planning ayant une adresse e-mail.', 'source' => 'Planning'],
        'adherents' => ['label' => 'Adhérents à jour',      'desc' => 'Adhérents dont la cotisation de l\'année en cours est validée.', 'source' => 'Adhésions'],
        'donateurs' => ['label' => 'Donateurs',             'desc' => 'Personnes ayant fait un don payé au cours des 24 derniers mois.', 'source' => 'Dons'],
        'contacts'  => ['label' => 'Contacts externes',     'desc' => 'Fiches actives de Prospection ayant une adresse e-mail.', 'source' => 'Prospection'],
        'manuel'    => ['label' => 'Ajouts manuels',        'desc' => 'Personnes saisies à la main, qui ne figurent dans aucune autre liste.', 'source' => 'Saisie ici'],
    ];
}

/**
 * Listes personnalisées créées par les admins (clé « list_<id> »). Vide tant que la migration 007 n'est pas passée.
 * @return array<string,array{label:string,desc:string,source:string,custom:true,id:int}>
 */
function mailing_custom_audiences(bool $refresh = false): array {
    static $cache = null;
    if ($cache !== null && !$refresh) return $cache;
    $cache = [];
    try {
        $pdo = _bootstrap_get_pdo();
        if ($pdo instanceof PDO) {
            foreach ($pdo->query("SELECT id, label, description FROM mailing_custom_lists ORDER BY label, id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cache['list_' . (int)$r['id']] = ['label' => (string)$r['label'], 'desc' => (string)$r['description'] !== '' ? (string)$r['description'] : 'Liste personnalisée.', 'source' => 'Liste perso', 'custom' => true, 'id' => (int)$r['id']];
            }
        }
    } catch (Throwable) {
        // migration 007 pas encore exécutée : seules les listes de base existent
    }
    return $cache;
}

/** @return array<string,array{label:string,desc:string,source:string}> */
function mailing_audiences(): array {
    return mailing_builtin_audiences() + mailing_custom_audiences();
}

/** Crée une liste personnalisée. Renvoie sa clé, ou un message d'erreur en second élément. @return array{0:?string,1:?string} */
function mailing_custom_list_create(PDO $pdo, string $label, string $desc, ?int $by): array {
    $label = trim(preg_replace('/\s+/u', ' ', $label) ?? '');
    if ($label === '') return [null, 'Donnez un nom à la liste.'];
    if (mb_strlen($label) > 80) return [null, 'Nom trop long (80 caractères maximum).'];
    foreach (mailing_audiences() as $a) {
        if (mb_strtolower($a['label']) === mb_strtolower($label)) return [null, 'Une liste porte déjà ce nom.'];
    }
    try {
        $pdo->prepare("INSERT INTO mailing_custom_lists (label, description, created_by) VALUES (?, ?, ?)")->execute([$label, mb_substr(trim($desc), 0, 190), $by]);
    } catch (Throwable) {
        return [null, "Exécutez d'abord la migration « mailing / 007_mailing_custom_lists.sql » (Admin → Migrations SQL)."];
    }
    $id = (int)$pdo->lastInsertId();
    mailing_custom_audiences(true);
    return ['list_' . $id, null];
}

function mailing_custom_list_update(PDO $pdo, string $key, string $label, string $desc): ?string {
    $a = mailing_custom_audiences()[$key] ?? null;
    if (!$a) return 'Liste introuvable.';
    $label = trim(preg_replace('/\s+/u', ' ', $label) ?? '');
    if ($label === '' || mb_strlen($label) > 80) return 'Nom invalide (1 à 80 caractères).';
    foreach (mailing_audiences() as $k => $o) {
        if ($k !== $key && mb_strtolower($o['label']) === mb_strtolower($label)) return 'Une liste porte déjà ce nom.';
    }
    $pdo->prepare("UPDATE mailing_custom_lists SET label = ?, description = ? WHERE id = ?")->execute([$label, mb_substr(trim($desc), 0, 190), $a['id']]);
    mailing_custom_audiences(true);
    return null;
}

/** Supprime une liste personnalisée et ses membres. Les newsletters déjà lancées gardent leurs destinataires. */
function mailing_custom_list_delete(PDO $pdo, string $key): bool {
    $a = mailing_custom_audiences()[$key] ?? null;
    if (!$a) return false;
    $pdo->prepare("DELETE FROM mailing_manual_contacts WHERE list_key = ?")->execute([$key]);
    $pdo->prepare("DELETE FROM mailing_exclusions WHERE list_key = ?")->execute([$key]);
    $pdo->prepare("DELETE FROM mailing_custom_lists WHERE id = ?")->execute([$a['id']]);
    mailing_custom_audiences(true);
    return true;
}

/**
 * Ajoute plusieurs personnes d'un coup à partir d'un texte collé : une personne par ligne, au format
 * « prenom nom <mail@x.fr> », « mail@x.fr ; Nom » ou simple adresse (virgules et points-virgules acceptés).
 * @return array{added:int,invalid:int}
 */
function mailing_import_to_list(PDO $pdo, string $key, string $text, ?int $by): array {
    $added = $invalid = 0;
    foreach (array_slice(preg_split('/\R/u', $text) ?: [], 0, 2000) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (!preg_match_all('/[^\s<>;,"\']+@[^\s<>;,"\']+/u', $line, $m) || !$m[0]) { $invalid++; continue; }
        $rest = str_replace($m[0], ' ', $line);
        $phone = '';
        if (preg_match('/(?<![\w@])(\+?\d[\d .\-()]{6,}\d)(?![\w@])/u', $rest, $pm)) {   // un numéro de téléphone dans la ligne
            $phone = mailing_phone_clean($pm[1]);
            if ($phone !== '') $rest = str_replace($pm[1], ' ', $rest);
        }
        $name = trim(preg_replace('/[<>;,"\']+/u', ' ', $rest) ?? '');
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        foreach ($m[0] as $addr) {
            $one = count($m[0]) === 1;
            if (mailing_add_to_list($pdo, $key, $addr, $one ? $name : '', $by, $one ? $phone : '') === null) $added++;
            else $invalid++;
        }
    }
    return ['added' => $added, 'invalid' => $invalid];
}

/**
 * Membres de départ d'une liste, issus des données existantes, sans les ajouts ni retraits manuels.
 * @return list<array{0:string,1:string}> couples [adresse brute, nom] — non filtrés, non dédoublonnés
 */
function mailing_source_rows(PDO $pdo, string $key): array {
    switch ($key) {
        case 'benevoles':
            $sql = "SELECT email, TRIM(CONCAT(first_name, ' ', last_name)) AS name FROM users
                    WHERE is_active = 1 " . (mailing_has_contact_flag($pdo) ? 'AND is_contact = 0 ' : '') . "AND deleted_at IS NULL AND email IS NOT NULL AND email <> ''";
            $st = $pdo->query($sql);
            break;
        case 'adherents':
            $st = $pdo->prepare("SELECT a.email, TRIM(CONCAT(a.prenom, ' ', a.nom)) AS name FROM adherents a
                    JOIN adhesions ad ON ad.adherent_id = a.id AND ad.annee = ? AND ad.statut = 'valide'
                    WHERE a.actif = 1 AND a.email IS NOT NULL AND a.email <> ''");
            $st->execute([(int)date('Y')]);
            break;
        case 'donateurs':
            $st = $pdo->query("SELECT donor_email AS email, TRIM(CONCAT(COALESCE(donor_first_name, ''), ' ', COALESCE(donor_last_name, ''))) AS name FROM donations
                    WHERE status = 'paid' AND donation_date >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH)
                      AND donor_email IS NOT NULL AND donor_email <> ''");
            break;
        case 'contacts':
            $st = $pdo->query("SELECT email, nom AS name FROM prospection_contacts
                    WHERE actif = 1 AND email IS NOT NULL AND email <> ''");
            break;
        default:
            return [];
    }
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // Un champ e-mail peut contenir plusieurs adresses (« a@x.fr ; b@y.fr »).
        foreach (preg_split('/[;,\s]+/', (string)$r['email'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $addr) {
            $out[] = [$addr, (string)$r['name']];
        }
    }
    return $out;
}

/**
 * Membres d'une liste : données existantes + ajouts manuels, hors personnes retirées de cette liste.
 * @return list<array{0:string,1:string,2:string}> triplets [adresse brute, nom, origine : 'source'|'manuel']
 */
function mailing_audience_rows(PDO $pdo, string $key): array {
    $excluded = [];
    $st = $pdo->prepare("SELECT email FROM mailing_exclusions WHERE list_key = ?");
    $st->execute([$key]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) $excluded[(string)$e] = true;

    $out = [];
    foreach (mailing_source_rows($pdo, $key) as [$addr, $name]) {
        if (isset($excluded[mb_strtolower(trim($addr))])) continue;
        $out[] = [$addr, $name, 'source'];
    }
    $st = $pdo->prepare("SELECT email, name FROM mailing_manual_contacts WHERE list_key = ?");
    $st->execute([$key]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($excluded[(string)$r['email']])) continue;
        $out[] = [(string)$r['email'], (string)$r['name'], 'manuel'];
    }
    return $out;
}

/** @return array<string,true> adresses (minuscules) désinscrites */
function mailing_suppressed(PDO $pdo): array {
    $set = [];
    foreach ($pdo->query("SELECT email FROM mailing_suppressions")->fetchAll(PDO::FETCH_COLUMN) as $e) $set[(string)$e] = true;
    return $set;
}

/**
 * Calcule les destinataires d'un ensemble de listes.
 * @param list<string> $keys
 * @param array<string,true> $skip adresses (minuscules) à ignorer : exclues de cette newsletter seulement
 * @return array{recipients:array<string,string>,per:array<string,int>,invalid:int,duplicates:int,suppressed:int}
 */
function mailing_resolve(PDO $pdo, array $keys, array $skip = []): array {
    $audiences = mailing_audiences();
    $suppressed = mailing_suppressed($pdo);
    $recipients = [];
    $per = [];
    $invalid = $duplicates = $suppressedN = 0;
    $seenSuppressed = [];

    foreach ($keys as $key) {
        if (!isset($audiences[$key])) continue;
        $per[$key] = 0;
        $inList = [];
        foreach (mailing_audience_rows($pdo, $key) as [$addr, $name]) {
            $addr = mb_strtolower(trim($addr));
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL) || strlen($addr) > 190) { $invalid++; continue; }
            if (isset($skip[$addr])) continue;
            if (isset($suppressed[$addr])) {
                if (!isset($seenSuppressed[$addr])) { $seenSuppressed[$addr] = true; $suppressedN++; }
                continue;
            }
            if (isset($inList[$addr])) continue;
            $inList[$addr] = true;
            $per[$key]++;
            if (isset($recipients[$addr])) { $duplicates++; continue; }
            $recipients[$addr] = $name;
        }
    }
    return ['recipients' => $recipients, 'per' => $per, 'invalid' => $invalid, 'duplicates' => $duplicates, 'suppressed' => $suppressedN];
}

/** @return array<string,true> adresses décochées pour cette newsletter */
function mailing_campaign_exclusions(PDO $pdo, int $campaignId): array {
    $st = $pdo->prepare("SELECT email FROM mailing_campaign_exclusions WHERE campaign_id = ?");
    $st->execute([$campaignId]);
    $set = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) $set[(string)$e] = true;
    return $set;
}

/** Remplace les exclusions d'une newsletter (adresses invalides ignorées). */
function mailing_save_campaign_exclusions(PDO $pdo, int $campaignId, array $emails): void {
    $pdo->prepare("DELETE FROM mailing_campaign_exclusions WHERE campaign_id = ?")->execute([$campaignId]);
    $ins = $pdo->prepare("INSERT IGNORE INTO mailing_campaign_exclusions (campaign_id, email) VALUES (?, ?)");
    foreach (array_slice($emails, 0, 5000) as $e) {
        $e = mb_strtolower(trim((string)$e));
        if (filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($e) <= 190) $ins->execute([$campaignId, $e]);
    }
}

/**
 * Annuaire des destinataires possibles : une ligne par adresse, avec ses listes d'origine.
 * @return array<string,array{name:string,lists:list<string>}>
 */
function mailing_directory(PDO $pdo): array {
    $dir = [];
    foreach (array_keys(mailing_audiences()) as $key) {
        foreach (mailing_resolve($pdo, [$key])['recipients'] as $email => $name) {
            $dir[$email]['name'] = ($dir[$email]['name'] ?? '') !== '' ? $dir[$email]['name'] : $name;
            $dir[$email]['lists'][] = $key;
        }
    }
    return $dir;
}

/** @return list<string> clés de listes valides extraites de la valeur stockée « a,b,c » */
function mailing_parse_audiences(string $stored): array {
    $valid = array_keys(mailing_audiences());
    return array_values(array_intersect($valid, array_filter(explode(',', $stored))));
}

function mailing_status_label(string $s): array {
    return [
        'draft'     => ['Brouillon', 'sand'],
        'queued'    => ['Planifié', 'blue'],
        'sending'   => ['En cours', 'amber'],
        'sent'      => ['Envoyé', 'green'],
        'cancelled' => ['Annulé', 'red'],
    ][$s] ?? [$s, 'sand'];
}

/* ---------- Contenu du message ---------- */

function mailing_unsubscribe_url(string $siteUrl, string $token): string {
    return rtrim($siteUrl, '/') . '/mailing/unsubscribe.php?t=' . $token;
}

/* ---------- Désinscription d'un créneau depuis un e-mail ---------- */

/** Signature du lien « Je ne peux pas venir » (aucun stockage : dérivée d'un secret serveur). */
function mailing_slot_cancel_sig(int $regId, int $volunteerId): string {
    $key = hash('sha256', 'slot-cancel|' . (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : ''));
    return substr(hash_hmac('sha256', $regId . ':' . $volunteerId, $key), 0, 32);
}

function mailing_slot_cancel_url(string $siteUrl, int $regId, int $volunteerId): string {
    return rtrim($siteUrl, '/') . '/mailing/slot_cancel.php?r=' . $regId . '&v=' . $volunteerId . '&s=' . mailing_slot_cancel_sig($regId, $volunteerId);
}

/* ---------- Envoi ---------- */

/** Fige la liste des destinataires d'une campagne due et la passe « en cours ». Renvoie leur nombre. */
function mailing_start(PDO $pdo, int $campaignId): int {
    $st = $pdo->prepare("SELECT audiences FROM mailing_campaigns WHERE id = ? AND status = 'queued'");
    $st->execute([$campaignId]);
    $stored = $st->fetchColumn();
    if ($stored === false) return 0;

    $res = mailing_resolve($pdo, mailing_parse_audiences((string)$stored), mailing_campaign_exclusions($pdo, $campaignId));
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO mailing_recipients (campaign_id, email, name, token) VALUES (?, ?, ?, ?)");
        foreach ($res['recipients'] as $email => $name) {
            $ins->execute([$campaignId, $email, mb_substr($name, 0, 190), bin2hex(random_bytes(16))]);
        }
        $n = count($res['recipients']);
        $pdo->prepare("UPDATE mailing_campaigns SET status = 'sending', recipients_total = ?, started_at = NOW() WHERE id = ?")->execute([$n, $campaignId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $n;
}

/**
 * Envoie au plus $limit messages en attente. Clôt les campagnes terminées.
 * @return array{sent:int,failed:int}
 */
function mailing_send_batch(PDO $pdo, int $limit = MAILING_BATCH_SIZE): array {
    $due = $pdo->query("SELECT id FROM mailing_campaigns WHERE status = 'queued' AND (scheduled_at IS NULL OR scheduled_at <= NOW()) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($due as $id) mailing_start($pdo, (int)$id);

    $sent = $failed = 0;
    $st = $pdo->prepare("SELECT r.id, r.email, r.token, r.attempts, c.subject, c.preheader, c.blocks, c.site_url
        FROM mailing_recipients r JOIN mailing_campaigns c ON c.id = r.campaign_id
        WHERE r.status = 'pending' AND c.status = 'sending'
        ORDER BY r.id LIMIT " . max(1, $limit));
    $st->execute();
    $suppressed = mailing_suppressed($pdo);
    require_once __DIR__ . '/delivery.php';
    $track  = mailing_delivery_ready($pdo);
    $setMid = $track ? $pdo->prepare("UPDATE mailing_recipients SET message_id = ?, delivery_status = NULL, delivery_detail = NULL, delivery_at = NULL WHERE id = ?") : null;
    $ok  = $pdo->prepare("UPDATE mailing_recipients SET status = 'sent', attempts = attempts + 1, sent_at = NOW(), error = NULL WHERE id = ?");
    $ko  = $pdo->prepare("UPDATE mailing_recipients SET status = IF(attempts + 1 >= ?, 'failed', 'pending'), attempts = attempts + 1, error = ? WHERE id = ?");

    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // Désinscrit depuis le lancement de la campagne : on n'envoie plus rien.
        if (isset($suppressed[$r['email']])) {
            $ko->execute([1, 'Désinscrit', $r['id']]);
            $failed++;
            continue;
        }
        $url = mailing_unsubscribe_url((string)$r['site_url'], (string)$r['token']);
        $mid = suite_mail_new_message_id('mailing');   // retrouvé dans le journal Postfix : suivi de remise
        $err = suite_mail_send(
            (string)$r['email'], (string)$r['subject'],
            mailing_render_text($r, $url), mailing_render_html($r, $url, (string)$r['site_url']), [], 'mailing',
            ['List-Unsubscribe' => '<' . $url . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', 'Precedence' => 'bulk', 'Message-ID' => $mid]
        );
        if ($err === null) {
            $ok->execute([$r['id']]);
            if ($track) $setMid->execute([$mid, $r['id']]);
            $sent++;
        } else {
            $ko->execute([MAILING_MAX_ATTEMPTS, mb_substr($err, 0, 255), $r['id']]);
            $failed++;
        }
    }

    $pdo->exec("UPDATE mailing_campaigns c SET status = 'sent', finished_at = NOW()
        WHERE c.status = 'sending' AND NOT EXISTS (SELECT 1 FROM mailing_recipients r WHERE r.campaign_id = c.id AND r.status = 'pending')");
    return ['sent' => $sent, 'failed' => $failed];
}

/**
 * Renvoie le message d'une campagne déjà partie à UNE adresse (demande individuelle, ou nouvel essai après refus).
 * Réutilise la ligne du destinataire (même lien de désinscription) ou en crée une si l'adresse n'était pas dans la liste.
 * Renvoie null si le message est parti, sinon le motif du refus.
 */
function mailing_resend(PDO $pdo, int $campaignId, string $email, string $name = ''): ?string {
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) return 'Adresse e-mail invalide.';
    $st = $pdo->prepare("SELECT subject, preheader, blocks, site_url, status FROM mailing_campaigns WHERE id = ?");
    $st->execute([$campaignId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return 'Newsletter introuvable.';
    if (!in_array($c['status'], ['sent', 'sending'], true)) return "Cette newsletter n'a pas encore été envoyée.";
    if (isset(mailing_suppressed($pdo)[$email])) return 'Cette personne s\'est désinscrite : aucun envoi.';

    $st = $pdo->prepare("SELECT id, token FROM mailing_recipients WHERE campaign_id = ? AND email = ?");
    $st->execute([$campaignId, $email]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        $pdo->prepare("INSERT INTO mailing_recipients (campaign_id, email, name, token, status) VALUES (?, ?, ?, ?, 'pending')")
            ->execute([$campaignId, $email, mb_substr($name, 0, 190), bin2hex(random_bytes(16))]);
        $pdo->prepare("UPDATE mailing_campaigns SET recipients_total = recipients_total + 1 WHERE id = ?")->execute([$campaignId]);
        $st->execute([$campaignId, $email]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    }

    require_once __DIR__ . '/delivery.php';
    $url = mailing_unsubscribe_url((string)$c['site_url'], (string)$r['token']);
    $mid = suite_mail_new_message_id('mailing');
    $row = ['subject' => $c['subject'], 'preheader' => $c['preheader'], 'blocks' => $c['blocks'], 'site_url' => $c['site_url']];
    $err = suite_mail_send(
        $email, (string)$c['subject'],
        mailing_render_text($row, $url), mailing_render_html($row, $url, (string)$c['site_url']), [], 'mailing',
        ['List-Unsubscribe' => '<' . $url . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', 'Precedence' => 'bulk', 'Message-ID' => $mid]
    );
    if ($err !== null) {
        $pdo->prepare("UPDATE mailing_recipients SET status = 'failed', attempts = attempts + 1, error = ? WHERE id = ?")
            ->execute([mb_substr($err, 0, 255), $r['id']]);
        return $err;
    }
    $pdo->prepare("UPDATE mailing_recipients SET status = 'sent', attempts = attempts + 1, sent_at = NOW(), error = NULL WHERE id = ?")->execute([$r['id']]);
    if (mailing_delivery_ready($pdo)) {
        $pdo->prepare("UPDATE mailing_recipients SET message_id = ?, delivery_status = NULL, delivery_detail = NULL, delivery_at = NULL WHERE id = ?")->execute([$mid, $r['id']]);
    }
    return null;
}

/** Adresse et campagne liées à un jeton de désinscription (newsletter ou message automatique), ou null. */
function mailing_token_owner(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
    $st = $pdo->prepare("SELECT email, campaign_id FROM mailing_recipients WHERE token = ?");
    $st->execute([$token]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        try {
            $st = $pdo->prepare("SELECT email, NULL AS campaign_id FROM mailing_auto_log WHERE token = ?");
            $st->execute([$token]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            $r = false; // migration des messages automatiques pas encore exécutée
        }
    }
    return $r ?: null;
}

/** Désinscrit l'adresse liée à un jeton. Renvoie l'adresse, ou null si le jeton est inconnu. */
function mailing_unsubscribe(PDO $pdo, string $token): ?string {
    $r = mailing_token_owner($pdo, $token);
    if (!$r) return null;
    $pdo->prepare("INSERT IGNORE INTO mailing_suppressions (email, campaign_id) VALUES (?, ?)")->execute([$r['email'], $r['campaign_id']]);
    return (string)$r['email'];
}

/* ---------- Aides pour les pages ---------- */

function mailing_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function mailing_pdo(): PDO {
    $pdo = _bootstrap_get_pdo();
    if (!($pdo instanceof PDO)) {
        http_response_code(500);
        echo "Connexion base de données indisponible.";
        exit;
    }
    return $pdo;
}

/** Vrai si les tables du module existent (migration exécutée). */
function mailing_tables_ready(PDO $pdo): bool {
    try {
        $pdo->query("SELECT 1 FROM mailing_campaigns LIMIT 1");
        $pdo->query("SELECT 1 FROM mailing_suppressions LIMIT 1");
        $pdo->query("SELECT 1 FROM mailing_manual_contacts LIMIT 1");
        $pdo->query("SELECT 1 FROM mailing_exclusions LIMIT 1");
        return true;
    } catch (Throwable) {
        return false;
    }
}

function mailing_csrf(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['mailing_csrf'])) $_SESSION['mailing_csrf'] = bin2hex(random_bytes(24));
    return (string)$_SESSION['mailing_csrf'];
}

function mailing_csrf_ok(): bool {
    return hash_equals(mailing_csrf(), (string)($_POST['csrf'] ?? ''));
}

function mailing_flash(?string $msg = null, string $type = 'ok'): ?array {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if ($msg !== null) { $_SESSION['mailing_flash'] = [$type, $msg]; return null; }
    $f = $_SESSION['mailing_flash'] ?? null;
    unset($_SESSION['mailing_flash']);
    return $f;
}

function mailing_redirect(string $page): never {
    header('Location: ' . suite_base() . '/mailing/' . $page);
    exit;
}

/** Début de page commun : en-tête HTML, barre latérale, fil d'Ariane. */
function mailing_page_start(string $title, string $activeItem, string $crumb, string $actions = ''): void {
    $h = 'mailing_h';
    ?><!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <title><?= $h($title) ?> — Touraine-Ukraine</title>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <link rel="stylesheet" href="<?= $h(suite_base()) ?>/assets/css/suite_nav.css<?= suite_css_v() ?>"><?= function_exists('suite_pwa_head') ? suite_pwa_head() : '' ?>
  <style>
    body.tu-v2 { display: block; }
    body.tu-v2 .tu-main { margin-left: var(--tu-sw); padding: 24px; }
    @media (max-width: 900px) { body.tu-v2 .tu-main { margin-left: 0; padding: 16px; padding-top: 70px; } }
    .ml-card-h { padding: 14px 18px; border-bottom: 1px solid var(--tu-ink-100); }
    .ml-card-h b { font-family: var(--tu-font-d); font-size: 14px; }
    .ml-card-h p { margin: 2px 0 0; font-size: 12px; color: var(--tu-ink-300); }
    .ml-card-b { padding: 16px 18px; }
    .ml-grid { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); }
    .ml-pill { display: inline-block; font-size: 11.5px; font-weight: 700; padding: 3px 9px; border-radius: 20px; background: var(--tu-sand-100, #f5ead8); color: var(--tu-ink-500); }
    .ml-pill-green { background: var(--tu-green-soft); color: var(--tu-green-main); }
    .ml-pill-red { background: var(--tu-red-soft); color: var(--tu-red-main); }
    .ml-pill-amber, .ml-pill-blue { background: #fdf0e3; color: #b85e1e; }
    .ml-pill-blue { background: #e4ecf5; color: #2a5fa0; }
    .ml-bar { height: 8px; border-radius: 5px; background: var(--tu-ink-100); overflow: hidden; }
    .ml-bar > i { display: block; height: 100%; background: var(--tu-amber-500); }
    .ml-muted { color: var(--tu-ink-300); font-size: 12px; }
    .ml-lbl { display: block; font-size: 12px; font-weight: 700; color: var(--tu-ink-500); margin: 0 0 6px; }
    .ml-field { margin-bottom: 16px; }
    .ml-field .tu-input { width: 100%; box-sizing: border-box; }
  </style>
</head>
<body class="tu-v2">
<?php
    require_once dirname(__DIR__, 2) . '/shared/suite_nav.php';
    suite_nav_render('mailing', $activeItem);
    $flash = mailing_flash();
?>
<div class="tu-main">
  <div class="tu-topbar">
    <div class="tu-bc">
      <a href="<?= $h(suite_base()) ?>/index.php" style="color:inherit;text-decoration:none;">Accueil</a>
      <span class="tu-bc-sep">›</span>
      <a href="<?= $h(suite_base()) ?>/mailing/index.php" style="color:inherit;text-decoration:none;">Mailing</a>
      <span class="tu-bc-sep">›</span>
      <span class="tu-bc-cur"><?= $h($crumb) ?></span>
    </div>
    <?php if ($actions !== ''): ?><div class="tu-topbar-acts"><?= $actions ?></div><?php endif; ?>
  </div>
  <div class="tu-pg">
  <?php if ($flash): ?>
    <?php [$ft, $fm] = $flash; ?>
    <div style="background:<?= $ft === 'ok' ? 'var(--tu-green-soft)' : 'var(--tu-red-soft)' ?>;border-radius:12px;padding:12px 16px;margin-bottom:16px;color:<?= $ft === 'ok' ? 'var(--tu-green-main)' : 'var(--tu-red-main)' ?>;font-size:13px;"><?= $h($fm) ?></div>
  <?php endif; ?>
<?php
}

function mailing_page_end(): void {
    ?>
  </div>
</div><!-- /tu-main -->
</body>
</html>
<?php
}

/** Bloc « migration à exécuter » quand les tables n'existent pas encore. */
function mailing_migration_notice(): void {
    ?>
    <div class="tu-card" style="padding:20px;">
      <div style="font-weight:800;margin-bottom:6px;">Migration SQL à exécuter</div>
      <div style="font-size:13px;color:var(--tu-ink-400);">
        Les tables du module Mailing n'existent pas encore. Exécutez la migration
        <code>mailing / 001_mailing.sql</code> depuis
        <a href="<?= mailing_h(suite_base()) ?>/admin/migrations.php" style="color:var(--tu-amber-600);font-weight:700;">Migrations SQL</a>.
      </div>
    </div>
    <?php
}

/* ---------- Gestion des listes (pages admin) ---------- */

/**
 * Membres d'une liste, dédoublonnés, avec leur choix de newsletter.
 * @return list<array{email:string,name:string,phone:string,type:string,origin:string,suppressed:bool}>
 */
function mailing_members(PDO $pdo, string $key): array {
    $suppressed = mailing_suppressed($pdo);
    $cards = mailing_contact_cards($pdo);
    $seen = [];
    foreach (mailing_audience_rows($pdo, $key) as [$addr, $name, $origin]) {
        $addr = mb_strtolower(trim($addr));
        if (!filter_var($addr, FILTER_VALIDATE_EMAIL) || strlen($addr) > 190) continue;
        // Un ajout manuel prime sur la source : on le garde pour pouvoir le supprimer.
        if (isset($seen[$addr]) && $origin !== 'manuel') continue;
        $card = $cards[$addr] ?? ['name' => '', 'phone' => '', 'type' => '', 'id' => 0];
        $seen[$addr] = ['email' => $addr, 'name' => $card['name'] !== '' ? $card['name'] : trim($name), 'phone' => $card['phone'], 'type' => $card['type'], 'origin' => $origin, 'suppressed' => isset($suppressed[$addr])];
    }
    $members = array_values($seen);
    usort($members, static fn(array $a, array $b): int => strcasecmp($a['name'] !== '' ? $a['name'] : $a['email'], $b['name'] !== '' ? $b['name'] : $b['email']));
    return $members;
}

/** @return list<array{email:string,name:string}> personnes retirées de la liste (encore présentes dans les données existantes ou non) */
function mailing_excluded_members(PDO $pdo, string $key): array {
    $st = $pdo->prepare("SELECT email FROM mailing_exclusions WHERE list_key = ? ORDER BY email");
    $st->execute([$key]);
    $names = [];
    foreach (mailing_source_rows($pdo, $key) as [$addr, $name]) $names[mb_strtolower(trim($addr))] = trim($name);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) $out[] = ['email' => (string)$e, 'name' => $names[(string)$e] ?? ''];
    return $out;
}

/** Retire une personne d'une liste (ajout manuel supprimé, ou exclusion d'une personne issue des données existantes). */
function mailing_remove_from_list(PDO $pdo, string $key, string $email, ?int $by): void {
    $pdo->prepare("DELETE FROM mailing_manual_contacts WHERE list_key = ? AND email = ?")->execute([$key, $email]);
    $pdo->prepare("INSERT IGNORE INTO mailing_exclusions (list_key, email, created_by) VALUES (?, ?, ?)")->execute([$key, $email, $by]);
}

/** Ajoute une personne à une liste. Renvoie un message d'erreur ou null. */
function mailing_add_to_list(PDO $pdo, string $key, string $email, string $name, ?int $by, string $phone = ''): ?string {
    $email = mb_strtolower(trim($email));
    if (!isset(mailing_audiences()[$key])) return "Liste inconnue.";
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) return "Adresse e-mail invalide.";
    $pdo->prepare("DELETE FROM mailing_exclusions WHERE list_key = ? AND email = ?")->execute([$key, $email]);
    $pdo->prepare("INSERT INTO mailing_manual_contacts (list_key, email, name, created_by) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name = VALUES(name)")->execute([$key, $email, mb_substr(trim($name), 0, 190), $by]);
    mailing_contact_save($pdo, $email, $name, $phone, false);
    return null;
}

/** Téléphone nettoyé (chiffres, +, espaces) ou chaîne vide s'il n'a pas l'air d'un numéro. */
function mailing_phone_clean(string $raw): string {
    $p = trim((string)preg_replace('/[^\d+ ().\-]/u', '', $raw));
    $p = trim((string)preg_replace('/\s+/u', ' ', $p));
    $digits = strlen((string)preg_replace('/\D/', '', $p));
    return ($digits >= 7 && $digits <= 15) ? mb_substr($p, 0, 30) : '';
}

/** La colonne users.is_contact existe-t-elle (migration 008) ? */
function mailing_has_contact_flag(PDO $pdo): bool {
    static $has = null;
    if ($has === null) {
        try { $has = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'is_contact'")->fetchColumn(); }
        catch (Throwable) { $has = false; }
    }
    return $has;
}

/** Découpe « Prénom Nom » en [prénom, nom]. @return array{0:string,1:string} */
function mailing_split_name(string $name): array {
    $name = trim((string)preg_replace('/\s+/u', ' ', $name));
    if ($name === '') return ['', ''];
    $p = explode(' ', $name, 2);
    return [mb_substr($p[0], 0, 100), mb_substr($p[1] ?? '', 0, 100)];
}

/**
 * Enregistre la fiche d'une personne : c'est la table des utilisateurs, source unique des personnes de la suite.
 * Une adresse inconnue crée une personne de type « contact » (is_contact = 1 : sans accès, hors bénévoles du planning).
 * $overwrite = false : ne remplace pas une valeur connue par une valeur vide ; true : remplace (modification depuis la fiche).
 */
function mailing_contact_save(PDO $pdo, string $email, string $name, string $phone, bool $overwrite): void {
    if (!mailing_has_contact_flag($pdo)) return;   // migration 008 pas encore exécutée
    $email = mb_strtolower(trim($email));
    [$first, $last] = mailing_split_name($name);
    $phone = mailing_phone_clean($phone);
    $st = $pdo->prepare("SELECT id, first_name, last_name, phone FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL ORDER BY is_active DESC, id LIMIT 1");
    $st->execute([$email]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        if ($first === '') { $first = mb_substr((string)strstr($email, '@', true), 0, 100); }
        $pdo->prepare("INSERT INTO users (first_name, last_name, email, phone, presence_status, is_active, is_contact) VALUES (?, ?, ?, ?, 'permanent', 1, 1)")
            ->execute([$first, $last, $email, $phone !== '' ? $phone : null]);
        return;
    }
    $newFirst = $u['first_name']; $newLast = $u['last_name']; $newPhone = $u['phone'];
    if ($first !== '' && ($overwrite || trim((string)$u['first_name'] . (string)$u['last_name']) === '')) { $newFirst = $first; $newLast = $last; }
    if ($overwrite) $newPhone = $phone !== '' ? $phone : null;
    elseif ($phone !== '' && trim((string)$u['phone']) === '') $newPhone = $phone;
    $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, phone = ? WHERE id = ?")->execute([$newFirst, $newLast, $newPhone, $u['id']]);
}

/**
 * Fiches par adresse (minuscules) : nom, téléphone et type de personne.
 * type : 'compte' (a un accès), 'benevole' (planning, sans accès), 'contact' (mailing seulement).
 * @return array<string,array{name:string,phone:string,type:string,id:int}>
 */
function mailing_contact_cards(PDO $pdo): array {
    $out = [];
    if (!mailing_has_contact_flag($pdo)) return $out;
    foreach ($pdo->query("SELECT id, email, TRIM(CONCAT(first_name, ' ', last_name)) AS name, phone, role, is_contact FROM users
            WHERE deleted_at IS NULL AND email IS NOT NULL AND email <> '' ORDER BY is_active ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $type = $r['role'] !== null && $r['role'] !== '' ? 'compte' : ((int)$r['is_contact'] === 1 ? 'contact' : 'benevole');
        foreach (preg_split('/[;,\s]+/', mb_strtolower((string)$r['email']), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $addr) {
            $out[$addr] = ['name' => (string)$r['name'], 'phone' => (string)($r['phone'] ?? ''), 'type' => $type, 'id' => (int)$r['id']];
        }
    }
    return $out;
}

/**
 * Change le type de personnes : « contact » (mailing seulement) ↔ « bénévole » (planning). Aucune ligne n'est supprimée ni
 * désactivée : la personne garde son historique. Les personnes avec un accès (compte) ne sont jamais converties.
 * @param list<string> $emails
 * @return array{done:int,skipped:int}
 */
function mailing_set_kind(PDO $pdo, array $emails, string $kind): array {
    $res = ['done' => 0, 'skipped' => 0];
    $cards = mailing_contact_cards($pdo);
    $flag = $kind === 'contact' ? 1 : 0;
    foreach (array_unique(array_map(static fn($e) => mb_strtolower(trim((string)$e)), $emails)) as $e) {
        $c = $cards[$e] ?? null;
        if (!$c || $c['type'] === 'compte') { $res['skipped']++; continue; }
        $pdo->prepare("UPDATE users SET is_contact = ? WHERE id = ?")->execute([$flag, $c['id']]);
        $res['done']++;
    }
    return $res;
}

/**
 * Déplace (ou copie) des personnes d'une liste vers une autre.
 * Une personne issue des données existantes (bénévoles, adhérents…) est ajoutée à la liste d'arrivée comme ajout manuel ;
 * en déplacement, elle est en plus retirée de la liste de départ (elle reste dans les autres listes).
 * @param list<string> $emails
 * @return array{done:int,skipped:int}
 */
function mailing_move_members(PDO $pdo, string $from, string $to, array $emails, bool $copy, ?int $by): array {
    $res = ['done' => 0, 'skipped' => 0];
    $audiences = mailing_audiences();
    if ($from === $to || !isset($audiences[$from], $audiences[$to])) { $res['skipped'] = count($emails); return $res; }
    $names = [];
    foreach (mailing_members($pdo, $from) as $m) $names[$m['email']] = $m['name'];
    $pdo->beginTransaction();
    try {
        foreach (array_unique(array_map(static fn($e) => mb_strtolower(trim((string)$e)), $emails)) as $e) {
            if ($e === '' || !isset($names[$e])) { $res['skipped']++; continue; }   // n'est plus dans la liste de départ
            if (mailing_add_to_list($pdo, $to, $e, $names[$e], $by) !== null) { $res['skipped']++; continue; }
            if (!$copy) mailing_remove_from_list($pdo, $from, $e, $by);
            $res['done']++;
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $res;
}

/** Enregistre le refus de newsletter d'une personne, à sa demande (le lien de l'e-mail fait la même chose lui-même). */
function mailing_suppress(PDO $pdo, string $email): void {
    $pdo->prepare("INSERT IGNORE INTO mailing_suppressions (email, source) VALUES (?, 'admin')")->execute([mb_strtolower(trim($email))]);
}

function mailing_unsuppress(PDO $pdo, string $email): void {
    $pdo->prepare("DELETE FROM mailing_suppressions WHERE email = ?")->execute([mb_strtolower(trim($email))]);
}
