<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/app_auth.php';

// GET  ?wilaya=&q=&limit=&offset=  -> VERIFIED mosques only.
// POST {name_ar, name_fr?, wilaya, commune?, address?, lat?, lng?,
//       imam_name?, muezzin_name?, iqamah_offsets?{fajr..isha minutes},
//       jumuah_time? HH:MM, contact?, source_note?, website(honeypot),
//       csrf_token} -> stored as 'pending'. NEVER auto-published:
// the owner verifies it first (owner review). Sign-in optional.
api_bootstrap();
// v17.6: unused by the shipped app/landing — OFF by default (410).
// Re-enable only deliberately via settings.api_mosques_enabled=1 (docs/V176-ENDPOINTS.md).
api_require_enabled('api_mosques_enabled', 'mosques');
session_start_secure();

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $wilaya = trim((string)($_GET['wilaya'] ?? ''));
        $q = trim((string)($_GET['q'] ?? ''));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        if (mb_strlen($wilaya) > 100 || mb_strlen($q) > 100) {
            json_response(['error' => 'Search text too long.'], 422);
        }
        $where = ["status = 'verified'"];
        $params = [];
        if ($wilaya !== '') {
            $where[] = 'wilaya = ?';
            $params[] = $wilaya;
        }
        if ($q !== '') {
            // Escape LIKE wildcards in user input; value stays a bound parameter.
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = '(name_ar LIKE ? OR name_fr LIKE ? OR commune LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        // `contact` is deliberately NOT public: it may be a personal
        // phone number from a submission; admins see it, the world does not.
        $sql = 'SELECT id, name_ar, name_fr, wilaya, commune, address, lat, lng,
                       imam_name, muezzin_name, iqamah_offsets, jumuah_time, verified_at
                FROM mosques WHERE ' . implode(' AND ', $where) . '
                ORDER BY wilaya ASC, name_ar ASC LIMIT ? OFFSET ?';
        $stmt = db()->prepare($sql);
        $i = 1;
        foreach ($params as $param) {
            $stmt->bindValue($i++, $param);
        }
        $stmt->bindValue($i++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['iqamah_offsets'] = $row['iqamah_offsets']
                ? json_decode((string)$row['iqamah_offsets'], true) : null;
            // Aliases for simple clients.
            $row['name'] = $row['name_ar'];
            $row['imam'] = $row['imam_name'];
            $row['muezzin'] = $row['muezzin_name'];
            $row['iqamah'] = null;
            if (is_array($row['iqamah_offsets'])) {
                $parts = [];
                foreach ($row['iqamah_offsets'] as $prayer => $mins) {
                    $parts[] = ucfirst($prayer) . ' +' . (int)$mins;
                }
                $row['iqamah'] = implode(' · ', $parts);
            }
            $row['lat'] = $row['lat'] === null ? null : (float)$row['lat'];
            $row['lng'] = $row['lng'] === null ? null : (float)$row['lng'];
        }
        unset($row);
        json_response(['mosques' => $rows, 'count' => count($rows)]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    $input = json_body();
    csrf_verify_api($input);
    if (honeypot_tripped($input)) {
        json_response(['ok' => true, 'status' => 'pending'], 201);
    }
    rate_limit_or_429('mosque_submit', 3, 86400);

    $nameAr = input_str($input, 'name_ar', 190) ?: input_str($input, 'name', 190);
    $nameFr = input_str($input, 'name_fr', 190);
    $wilaya = input_str($input, 'wilaya', 100);
    $commune = input_str($input, 'commune', 100);
    $address = input_str($input, 'address', 300);
    $imam = input_str($input, 'imam_name', 120) ?: input_str($input, 'imam', 120);
    $muezzin = input_str($input, 'muezzin_name', 120) ?: input_str($input, 'muezzin', 120);
    $contact = input_str($input, 'contact', 190);
    $sourceNote = input_str($input, 'source_note', 500);
    $jumuah = input_str($input, 'jumuah_time', 5);

    $errors = [];
    if (mb_strlen($nameAr) < 3) {
        $errors[] = 'Mosque name (Arabic) is required.';
    }
    if ($wilaya === '') {
        $errors[] = 'Wilaya is required.';
    }
    $lat = $input['lat'] ?? null;
    $lng = $input['lng'] ?? null;
    if (($lat === null) !== ($lng === null)
        || ($lat !== null && (!is_numeric($lat) || (float)$lat < -90 || (float)$lat > 90))
        || ($lng !== null && (!is_numeric($lng) || (float)$lng < -180 || (float)$lng > 180))) {
        $errors[] = 'Coordinates are invalid.';
    }
    if ($jumuah !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jumuah)) {
        $errors[] = 'Jumuah time must be HH:MM.';
    }
    $iqamah = null;
    if (isset($input['iqamah']) && is_string($input['iqamah']) && trim($input['iqamah']) !== '') {
        // Simple-client free text, e.g. "Fajr +20 · Dhuhr +15 · Maghrib +5".
        $iqamah = [];
        if (preg_match_all('/(fajr|dhuhr|asr|maghrib|isha)\D{0,3}(\d{1,2})/i', $input['iqamah'], $m, PREG_SET_ORDER)) {
            foreach ($m as $pair) {
                $mins = (int)$pair[2];
                if ($mins >= 0 && $mins <= 90) {
                    $iqamah[strtolower($pair[1])] = $mins;
                }
            }
        }
        if ($iqamah === []) {
            $iqamah = null; // unparseable text is dropped, never stored raw
        }
    }
    if (isset($input['iqamah_offsets']) && $input['iqamah_offsets'] !== null) {
        if (!is_array($input['iqamah_offsets'])) {
            $errors[] = 'Iqamah offsets must be an object.';
        } else {
            $iqamah = [];
            foreach (['fajr', 'dhuhr', 'asr', 'maghrib', 'isha'] as $prayer) {
                if (isset($input['iqamah_offsets'][$prayer])) {
                    $mins = $input['iqamah_offsets'][$prayer];
                    if (!is_numeric($mins) || (int)$mins < 0 || (int)$mins > 90) {
                        $errors[] = 'Iqamah offset for ' . $prayer . ' must be 0-90 minutes.';
                    } else {
                        $iqamah[$prayer] = (int)$mins;
                    }
                }
            }
            if ($iqamah === []) {
                $iqamah = null;
            }
        }
    }
    if ($errors !== []) {
        json_response(['error' => implode(' ', $errors)], 422);
    }

    $appUser = current_app_user();
    $stmt = db()->prepare(
        'INSERT INTO mosques (name_ar, name_fr, wilaya, commune, address, lat, lng,
                              imam_name, muezzin_name, iqamah_offsets, jumuah_time,
                              contact, status, submitted_by, source_note, ip_hash)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $nameAr,
        $nameFr !== '' ? $nameFr : null,
        $wilaya,
        $commune,
        $address !== '' ? $address : null,
        $lat === null ? null : (float)$lat,
        $lng === null ? null : (float)$lng,
        $imam !== '' ? $imam : null,
        $muezzin !== '' ? $muezzin : null,
        $iqamah === null ? null : json_encode($iqamah),
        $jumuah !== '' ? $jumuah . ':00' : null,
        $contact !== '' ? $contact : null,
        'pending',
        $appUser ? (int)$appUser['id'] : null,
        $sourceNote !== '' ? $sourceNote : null,
        client_ip_hash(),
    ]);
    json_response([
        'ok'     => true,
        'status' => 'pending',
        'note'   => 'Thank you. The mosque will appear after verification by the team.',
    ], 201);
} catch (Throwable $ex) {
    error_log('mosques api failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
