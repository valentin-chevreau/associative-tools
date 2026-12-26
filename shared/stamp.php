<?php
declare(strict_types=1);

/**
 * shared/stamp.php — tampon de l'association pour les pages HTML imprimables.
 * Réglé dans Documents → Réglages (image téléversée ou tampon généré, interrupteur global).
 * Même rendu que le tampon des PDF du module Documents.
 */

if (!function_exists('suite_stamp_html')) {
    /**
     * @param string $date  date affichée sur le tampon généré (jj/mm/aaaa)
     * @return string HTML (img ou svg) ; chaîne vide si le tampon est désactivé ou indisponible
     */
    function suite_stamp_html(PDO $pdo, string $date): string {
        try {
            $s = $pdo->query("SELECT * FROM document_settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) { return ''; }
        if (!$s || !array_key_exists('stamp_enabled', $s) || empty($s['stamp_enabled'])) return '';

        $e = static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $path = (string)($s['stamp_path'] ?? '');
        if ($path !== '') {
            $abs = realpath(dirname(__DIR__) . '/documents/' . $path);
            $root = realpath(dirname(__DIR__) . '/documents/uploads');
            if ($abs && $root && str_starts_with($abs, $root . DIRECTORY_SEPARATOR) && is_file($abs)) {
                $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][strtolower(pathinfo($abs, PATHINFO_EXTENSION))] ?? '';
                if ($mime !== '') return '<img alt="Tampon" style="height:90px;max-width:220px;object-fit:contain;" src="data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($abs)) . '">';
            }
        }

        $parts = preg_split('/[\r\n,]+/', trim((string)($s['address'] ?? ''))) ?: [];
        $city = trim((string)preg_replace('/^\d{4,5}\s*/', '', trim((string)end($parts))));
        $lines = array_values(array_filter([
            mb_strtoupper(trim((string)($s['association_name'] ?? ''))),
            trim((string)($s['association_subtitle'] ?? '')),
            trim(($city !== '' ? $city . ' · ' : '') . $date),
        ], static fn(string $l): bool => $l !== ''));
        if (!$lines) return '';

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 230 120" width="200" height="104" role="img" aria-label="Tampon" style="transform:rotate(-5deg);opacity:.85;">'
             . '<rect x="3" y="3" width="224" height="114" rx="4" fill="none" stroke="#1f3a8a" stroke-width="3"/>'
             . '<rect x="9" y="9" width="212" height="102" rx="2" fill="none" stroke="#1f3a8a" stroke-width="1"/>';
        $n = count($lines);
        foreach ($lines as $i => $l) {
            $size = $i === 0 ? 17 : 13;
            $len = mb_strlen($l);
            $size = min($size, 200 / max(1, $len * 0.62));
            $y = 28 + (84 / max(3, $n)) * ($i + 0.8) + ($n < 3 ? 14 : 0);
            $svg .= '<text x="115" y="' . round($y, 1) . '" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="' . round($size, 1) . '" font-weight="' . ($i === 0 ? '700' : '400') . '" fill="#1f3a8a">' . $e($l) . '</text>';
        }
        return $svg . '</svg>';
    }
}
