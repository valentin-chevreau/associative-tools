<?php
declare(strict_types=1);

/**
 * shared/org.php — identité de l'association (nom, RNA, SIRET, adresse…), SOURCE UNIQUE.
 *
 * Réglée depuis l'interface (Administration → Association, table suite_settings, migration 011).
 * Tant qu'une valeur n'a pas été enregistrée dans l'application, on retombe sur la variable ORG_* du .env
 * (ancien fonctionnement) : rien ne change pour les reçus tant que la page n'a pas été enregistrée.
 * Utilisé par les reçus fiscaux (donations) et le CMR (logistique).
 */

require_once __DIR__ . '/../donations/includes/env.php';

if (!function_exists('suite_org_fields')) {
    /** @return array<string,array{env:string,default:string}> clé de réglage => variable .env de repli */
    function suite_org_fields(): array {
        return [
            'org_name'         => ['env' => 'ORG_NAME',          'default' => 'ASSOCIATION'],
            'org_rna'          => ['env' => 'ORG_RNA',           'default' => ''],
            'org_siret'        => ['env' => 'ORG_SIRET',         'default' => ''],
            'org_address'      => ['env' => 'ORG_ADDRESS',       'default' => ''],
            'org_email'        => ['env' => 'ORG_EMAIL',         'default' => ''],
            'org_city'         => ['env' => 'ORG_CITY',          'default' => ''],
            'org_receipt_city' => ['env' => 'ORG_RECEIPT_CITY',  'default' => ''],
            'org_object'       => ['env' => 'ORG_OBJECT',        'default' => ''],
            'org_status'       => ['env' => 'ORG_STATUS',        'default' => "Organisme d'intérêt général"],
        ];
    }
}

if (!function_exists('suite_siret_format')) {
    /** SIRET « 123 456 789 00012 » (SIREN « 123 456 789 ») ; autre valeur : renvoyée telle quelle. */
    function suite_siret_format(string $v): string {
        $d = (string)preg_replace('/\D+/', '', $v);
        if (strlen($d) === 14) return substr($d, 0, 3) . ' ' . substr($d, 3, 3) . ' ' . substr($d, 6, 3) . ' ' . substr($d, 9);
        if (strlen($d) === 9)  return substr($d, 0, 3) . ' ' . substr($d, 3, 3) . ' ' . substr($d, 6);
        return trim($v);
    }
}

if (!function_exists('suite_org_db')) {
    /** Valeurs enregistrées dans l'application ; null si la table n'existe pas encore (migration 011). */
    function suite_org_db(?PDO $pdo = null): ?array {
        try {
            if ($pdo === null) {
                require_once __DIR__ . '/db.php';
                $pdo = suite_pdo();
            }
            $rows = $pdo->query("SELECT name, value FROM suite_settings WHERE name LIKE 'org\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
            return is_array($rows) ? array_map('strval', $rows) : [];
        } catch (Throwable) {
            return null;
        }
    }
}

if (!function_exists('suite_org')) {
    /** @return array<string,string> */
    function suite_org(?PDO $pdo = null): array {
        $db = suite_org_db($pdo) ?? [];
        $out = [];
        foreach (suite_org_fields() as $key => $f) {
            $out[$key] = array_key_exists($key, $db) ? $db[$key] : (string) env($f['env'], $f['default']);
        }
        $out['org_siret'] = suite_siret_format($out['org_siret']);
        return $out;
    }
}

if (!function_exists('suite_org_save')) {
    /** Enregistre les réglages (clés connues uniquement). */
    function suite_org_save(PDO $pdo, array $values, string $by = ''): void {
        $st = $pdo->prepare("INSERT INTO suite_settings (name, value, updated_by) VALUES (?, ?, ?)
                             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)");
        if (isset($values['org_siret'])) $values['org_siret'] = suite_siret_format((string)$values['org_siret']);
        foreach (array_keys(suite_org_fields()) as $key) {
            if (array_key_exists($key, $values)) $st->execute([$key, trim((string)$values[$key]), mb_substr($by, 0, 120)]);
        }
    }
}

if (!function_exists('suite_org_label')) {
    /** Nom de l'association pour les en-têtes et pieds de page (repli neutre tant que le nom n'est pas réglé). */
    function suite_org_label(): string {
        static $label = null;
        if ($label === null) {
            try { $n = trim((string)(suite_org()['org_name'] ?? '')); } catch (Throwable) { $n = ''; }
            $label = ($n === '' || $n === 'ASSOCIATION') ? 'Mon association' : $n;
        }
        return $label;
    }
}

if (!function_exists('suite_org_short')) {
    /** Nom sans le mot « Association » en tête, pour les phrases du type « l'association X ». */
    function suite_org_short(): string {
        $s = trim((string)preg_replace('/^association\s+/iu', '', suite_org_label()));
        return $s !== '' ? $s : suite_org_label();
    }
}

if (!function_exists('suite_org_email')) {
    /** E-mail de contact de l'association (réglage, sinon .env ORG_EMAIL) ; vide si non renseigné. */
    function suite_org_email(): string {
        static $mail = null;
        if ($mail === null) {
            try { $mail = trim((string)(suite_org()['org_email'] ?? '')); } catch (Throwable) { $mail = ''; }
        }
        return $mail;
    }
}

if (!function_exists('suite_org_domain')) {
    /** Domaine de l'association : celui de l'e-mail de contact, sinon celui de la requête. */
    function suite_org_domain(): string {
        $m = suite_org_email();
        if (str_contains($m, '@')) return strtolower(substr((string)strrchr($m, '@'), 1));
        $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
        return preg_match('/^[a-z0-9.-]+$/', $host) ? $host : 'localhost';
    }
}

if (!function_exists('suite_org_slug')) {
    /** Nom court en minuscules sans accents, pour les noms de fichiers. */
    function suite_org_slug(): string {
        $s = (string)(@iconv('UTF-8', 'ASCII//TRANSLIT', suite_org_short()) ?: suite_org_short());
        return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-') ?: 'association';
    }
}

if (!function_exists('suite_org_initials')) {
    /** Deux initiales, affichées quand aucun logo n'est défini. */
    function suite_org_initials(): string {
        $w = preg_split('/[^\p{L}\p{N}]+/u', suite_org_short(), -1, PREG_SPLIT_NO_EMPTY) ?: ['A'];
        $i = count($w) > 1 ? mb_substr($w[0], 0, 1) . mb_substr($w[1], 0, 1) : mb_substr($w[0], 0, 2);
        return mb_strtoupper($i);
    }
}
