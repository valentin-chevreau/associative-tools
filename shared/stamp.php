<?php
declare(strict_types=1);

/**
 * shared/stamp.php — tampon de l'association pour les pages HTML imprimables.
 * Réglé dans Documents → Réglages (image téléversée ou tampon généré, interrupteur global).
 * Même rendu que le tampon des PDF du module Documents.
 */

if (!function_exists('suite_org') && is_file(__DIR__ . '/org.php')) require_once __DIR__ . '/org.php';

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
                if ($mime !== '') return '<img alt="Tampon" style="height:' . round(80 * ((int)($s['stamp_scale'] ?? 100)) / 100) . 'px;max-width:220px;object-fit:contain;" src="data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($abs)) . '">';
            }
        }

        $ids = '';
        if (function_exists('suite_org')) {
            try {
                $o = suite_org($pdo);
                $ids = implode(' · ', array_filter([
                    trim((string)($o['org_rna'] ?? '')) !== '' ? 'RNA ' . trim((string)$o['org_rna']) : '',
                    trim((string)($o['org_siret'] ?? '')) !== '' ? 'SIRET ' . trim((string)$o['org_siret']) : '',
                ]));
            } catch (Throwable) {}
        }
        $scale = max(0.5, min(1.5, ((int)($s['stamp_scale'] ?? 100)) / 100));
        $split = static fn(string $t): array => array_values(array_filter(array_map('trim', preg_split('/\R/u', $t) ?: []), static fn(string $l): bool => $l !== ''));
        $address = trim((string)($s['address'] ?? ''));
        if ($address !== '' && !preg_match('/\R/u', $address)) $address = preg_replace('/,\s*(?=\d{5}\b)/u', "\n", $address) ?? $address;
        $lines = array_slice(array_values(array_filter(array_merge(
            [mb_strtoupper(trim((string)($s['association_name'] ?? ''))), trim((string)($s['association_subtitle'] ?? ''))],
            $split($address), [$ids], $split((string)($s['stamp_extra'] ?? '')), [$date]
        ), static fn(string $l): bool => $l !== '')), 0, 9);
        if (!$lines) return '';

        $uid = 'st' . substr(md5(implode('|', $lines)), 0, 6);
        $H = max(130, 30 + 19 * count($lines));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 230 ' . $H . '" width="' . round(190 * $scale) . '" height="' . round(190 * $scale * $H / 230) . '" role="img" aria-label="Tampon" style="transform:rotate(-4deg);">'
             . '<defs><filter id="' . $uid . '" x="-5%" y="-5%" width="110%" height="110%"><feTurbulence type="fractalNoise" baseFrequency="0.9" numOctaves="2" seed="4" result="n"/>'
             . '<feDisplacementMap in="SourceGraphic" in2="n" scale="1.6"/></filter></defs>'
             . '<g filter="url(#' . $uid . ')" fill="none" stroke="#1f3a8a">'
             . '<rect x="3" y="3" width="224" height="' . ($H - 6) . '" rx="3" stroke-width="3.2" opacity=".85"/>'
             . '<rect x="10" y="10" width="210" height="' . ($H - 20) . '" rx="2" stroke-width="1" opacity=".75"/>';
        $n = count($lines);
        $slot = ($H - 30) / max(3, $n);
        $txt = '';
        foreach ($lines as $i => $l) {
            $size = $i === 0 ? 17 : 12.5;
            $size = min($size, 196 / max(1, mb_strlen($l) * 0.6));
            $y = 15 + $slot * ($i + 0.8) + ($n < 3 ? $slot / 2 : 0);
            $txt .= '<text x="115" y="' . round($y, 1) . '" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="' . round($size, 1) . '" font-weight="' . ($i === 0 ? '700' : '400') . '" fill="#1f3a8a" stroke="none" opacity=".88">' . $e($l) . '</text>';
        }
        $seed = crc32(implode('|', $lines)); $dots = '';
        for ($k = 0; $k < 28; $k++) {
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff; $px = 12 + ($seed % 1000) / 1000 * 206;
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff; $py = 12 + ($seed % 1000) / 1000 * ($H - 24);
            $dots .= '<circle cx="' . round($px, 1) . '" cy="' . round($py, 1) . '" r="0.9" fill="#1f3a8a" stroke="none" opacity=".35"/>';
        }
        $svg .= '</g><g filter="url(#' . $uid . ')">' . $txt . $dots . '</g>';
        return $svg . '</svg>';
    }
}
