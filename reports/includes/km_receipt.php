<?php
declare(strict_types=1);

/**
 * reports/includes/km_receipt.php — reçu fiscal d'abandon de frais émis depuis la fiche bénévole.
 * Le reçu est un don « manuel » du module Dons (source_ref = KM-année-bénévole) : même série de numéros,
 * même PDF, même envoi. Un seul reçu par bénévole et par année.
 */

require_once dirname(__DIR__, 2) . '/donations/includes/receipt.php';

/** Total forfaitaire de l'année (un déplacement par événement passé avec présence). Nécessite metrics.php. */
function km_receipt_total(PDO $pdo, int $year, int $volunteerId): float {
    [$start, $end, $now] = rep_period($year);
    $p = rep_sql_parts($pdo);
    $st = $pdo->prepare("
        SELECT COALESCE(SUM(t.km), 0) FROM (
            SELECT DISTINCT e.id, b.km
            {$p['regFrom']}
            JOIN volunteer_km_bareme b ON b.event_type = e.event_type
            WHERE r.volunteer_id = :vid AND r.status = 'present' AND e.is_cancelled = 0
              AND {$p['startExpr']} BETWEEN :start AND :end AND {$p['endExpr']} < :now
        ) t
    ");
    $st->execute(['vid' => $volunteerId, 'start' => $start, 'end' => $end, 'now' => $now]);
    $km = (float)$st->fetchColumn();
    $r = $pdo->prepare('SELECT eur_per_km FROM volunteer_km_rate WHERE year = ?');
    $r->execute([$year]);
    return round($km * (float)($r->fetchColumn() ?: 0), 2);
}

/** @return array<int,array{id:int,receipt_number:string,receipt_date:string,amount:float}> reçus par bénévole */
function km_receipt_map(PDO $pdo, int $year): array {
    $out = [];
    try {
        $st = $pdo->prepare("SELECT id, source_ref, receipt_number, receipt_date, amount FROM donations WHERE source = 'manual' AND source_ref LIKE ?");
        $st->execute(['KM-' . $year . '-%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((string)$r['receipt_number'] === '') continue;
            $vid = (int)substr((string)$r['source_ref'], strlen('KM-' . $year . '-'));
            $out[$vid] = ['id' => (int)$r['id'], 'receipt_number' => (string)$r['receipt_number'], 'receipt_date' => (string)$r['receipt_date'], 'amount' => (float)$r['amount']];
        }
    } catch (Throwable) {}
    return $out;
}

/** Dernière adresse connue du bénévole dans les dons (reçu précédent ou même e-mail). */
function km_receipt_address(PDO $pdo, int $volunteerId): array {
    $empty = ['address' => '', 'postal_code' => '', 'city' => ''];
    try {
        $u = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $u->execute([$volunteerId]);
        $email = trim((string)$u->fetchColumn());
        $st = $pdo->prepare("SELECT donor_address, donor_postal_code, donor_city FROM donations
             WHERE donor_address <> '' AND ((source = 'manual' AND source_ref LIKE ?) OR (? <> '' AND donor_email = ?))
             ORDER BY donation_date DESC, id DESC LIMIT 1");
        $st->execute(['KM-%-' . $volunteerId, $email, $email]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['address' => (string)$r['donor_address'], 'postal_code' => (string)$r['donor_postal_code'], 'city' => (string)$r['donor_city']] : $empty;
    } catch (Throwable) { return $empty; }
}

/**
 * Crée le don et lui attribue le numéro suivant de la série des Dons.
 * @return array{id:int,receipt_number:string,amount:float}
 * @throws RuntimeException message affichable
 */
function km_receipt_issue(PDO $pdo, int $year, int $volunteerId, float $amount, array $adr): array {
    if ($year > (int)date('Y')) throw new RuntimeException('Année à venir : aucun reçu possible.');
    if ($amount <= 0) throw new RuntimeException('Montant nul : vérifiez les présences, le barème et le tarif au km.');
    $address = trim((string)($adr['address'] ?? ''));
    $zip = trim((string)($adr['postal_code'] ?? ''));
    $city = trim((string)($adr['city'] ?? ''));
    if ($address === '' || $zip === '' || $city === '') throw new RuntimeException("L'adresse complète du bénévole est obligatoire.");

    $u = $pdo->prepare('SELECT first_name, last_name, email FROM users WHERE id = ?');
    $u->execute([$volunteerId]);
    $user = $u->fetch(PDO::FETCH_ASSOC);
    if (!$user) throw new RuntimeException('Bénévole introuvable.');

    // Date du don : aujourd'hui pour l'année en cours, sinon le 31 décembre de l'année concernée.
    $date = $year === (int)date('Y') ? date('Y-m-d') : $year . '-12-31';
    $ref = 'KM-' . $year . '-' . $volunteerId;

    // Verrou : évite deux reçus pour le même bénévole ou deux fois le même numéro.
    $lock = 'tu_receipt_' . $year;
    $l = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $l->execute([$lock]);
    if ((int)$l->fetchColumn() !== 1) throw new RuntimeException('Une autre émission est en cours, réessayez.');
    try {
        $dup = $pdo->prepare("SELECT receipt_number FROM donations WHERE source = 'manual' AND source_ref = ? LIMIT 1");
        $dup->execute([$ref]);
        $existing = $dup->fetchColumn();
        if ($existing !== false) throw new RuntimeException('Un reçu existe déjà pour ce bénévole et cette année (' . $existing . ').');

        $number = receipt_next_number($pdo, $year);
        $st = $pdo->prepare("
            INSERT INTO donations (source, source_ref, donation_date, amount, currency, donor_first_name, donor_last_name, donor_email,
                donor_address, donor_postal_code, donor_city, donor_country, payment_method, status, donor_type, donation_kind,
                no_counterpart, receipt_eligible, receipt_number, receipt_date, raw_payload)
            VALUES ('manual', :ref, :d, :amount, 'EUR', :fn, :ln, :email,
                :adr, :zip, :city, 'France', 'Abandon de frais', 'paid', 'individual', 'cash',
                1, 1, :num, CURDATE(), :raw)
        ");
        $st->execute([
            'ref' => $ref, 'd' => $date, 'amount' => number_format($amount, 2, '.', ''),
            'fn' => (string)$user['first_name'], 'ln' => (string)$user['last_name'],
            'email' => trim((string)($user['email'] ?? '')) ?: null,
            'adr' => mb_substr($address, 0, 255), 'zip' => mb_substr($zip, 0, 10), 'city' => mb_substr($city, 0, 100),
            'num' => $number,
            'raw' => json_encode(['origin' => 'km_receipt', 'volunteer_id' => $volunteerId, 'year' => $year], JSON_UNESCAPED_UNICODE),
        ]);
        return ['id' => (int)$pdo->lastInsertId(), 'receipt_number' => $number, 'amount' => $amount];
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}
