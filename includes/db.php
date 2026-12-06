<?php
// ============================================================
// VERİTABANI - PDO bağlantısı ve yardımcıları
// ============================================================

/**
 * Tek bir PDO bağlantısı döndürür (istek başına bir kez kurulur).
 *
 * Ayarlar kök dizindeki config.db.php dosyasından okunur. O dosya
 * git'e gönderilmez; yoksa config.db.example.php kopyalanmalıdır.
 */
function db() {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $configPath = __DIR__ . '/../config.db.php';
    if (!file_exists($configPath)) {
        dbFail('config.db.php bulunamadi. config.db.example.php dosyasini'
             . ' config.db.php adiyla kopyalayip bilgileri doldurun.');
    }

    $cfg = require $configPath;
    if (!is_array($cfg) || empty($cfg['dbname'])) {
        dbFail('config.db.php gecerli bir ayar dizisi dondurmuyor.');
    }

    $charset = $cfg['charset'] ?? 'utf8mb4';
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $cfg['host'] ?? '127.0.0.1',
        (int)($cfg['port'] ?? 3306),
        $cfg['dbname'],
        $charset
    );

    try {
        $pdo = new PDO($dsn, $cfg['user'] ?? '', $cfg['pass'] ?? '', [
            // Hatalar sessizce yutulmasın
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            // Satırlar ilişkisel dizi gelsin: getProducts() vb. bugünküyle
            // aynı şekli döndürsün, şablonlar değişmesin
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Gerçek prepared statement kullan
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
    } catch (PDOException $e) {
        error_log('db(): baglanti kurulamadi - ' . $e->getMessage());
        dbFail('Veritabanina baglanilamadi. Sunucu calisiyor mu ve'
             . ' config.db.php bilgileri dogru mu kontrol edin.');
    }

    // DSN'deki charset yetmiyorsa diye bağlantı kodlamasını sabitle
    $pdo->exec("SET NAMES {$charset} COLLATE {$charset}_unicode_ci");

    return $pdo;
}

/**
 * Bağlantı/yapılandırma hatasında isteği sonlandırır.
 * CLI'da düz metin, webde 500 döner; ayrıntı kullanıcıya gösterilmez.
 */
function dbFail($mesaj) {
    error_log('DB: ' . $mesaj);
    if (php_sapi_name() === 'cli') {
        fwrite(STDERR, 'HATA: ' . $mesaj . PHP_EOL);
        exit(1);
    }
    http_response_code(500);
    exit('Veritabani hatasi. Lutfen daha sonra tekrar deneyin.');
}

/**
 * Sorguyu çalıştırıp hazırlanmış ifadeyi döndürür.
 */
function dbQuery($sql, $params = []) {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

/** Tüm satırları dizi olarak döndürür. */
function dbAll($sql, $params = []) {
    return dbQuery($sql, $params)->fetchAll();
}

/** Tek satır döndürür, yoksa null. */
function dbRow($sql, $params = []) {
    $row = dbQuery($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** Tek bir değer döndürür, yoksa null. */
function dbValue($sql, $params = []) {
    $val = dbQuery($sql, $params)->fetchColumn();
    return $val === false ? null : $val;
}

/**
 * Verilen işi tek bir transaction içinde çalıştırır.
 *
 * Bir admin işlemi birden fazla tabloya dokunuyorsa (örn. koleksiyon
 * silme = collections'tan sil + bagli products satirlarini guncelle)
 * mutlaka bunun icinden gecmeli. JSON surumundeki "iki editor ayni
 * anda kaydederse biri digerini ezer" sorununun cozumu budur.
 */
function dbTransaction(callable $is) {
    $pdo = db();
    if ($pdo->inTransaction()) return $is($pdo);

    $pdo->beginTransaction();
    try {
        $sonuc = $is($pdo);
        $pdo->commit();
        return $sonuc;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * JSON kolonları için: diziyi saklanacak metne çevirir.
 * Boş dizi de '[]' olarak yazılır, NULL ile karıştırılmaz.
 */
function dbJsonEncode($deger) {
    if ($deger === null) return null;
    return json_encode($deger, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * JSON kolonları için: saklanan metni diziye çevirir.
 * Bozuk/boş değerde $varsayilan döner, çağıran yer patlamaz.
 */
function dbJsonDecode($metin, $varsayilan = []) {
    if ($metin === null || $metin === '') return $varsayilan;
    if (is_array($metin)) return $metin;
    $cozulmus = json_decode($metin, true);
    return is_array($cozulmus) ? $cozulmus : $varsayilan;
}
