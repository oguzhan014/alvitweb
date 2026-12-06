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
 * İstek boyunca süren basit önbellek.
 *
 * JSON sürümünde getProducts() her çağrıldığında dosya yeniden
 * okunuyordu ve bu bazı yerlerde çok sık oluyordu (örn. searchProducts
 * her ürün için getCategoryById çağırıyor). Aynı davranışı veritabanında
 * tekrarlamak istek başına yüzlerce sorgu demek olurdu; bu yüzden
 * "hepsini yükle" fonksiyonları sonucu bir kez alıp saklar.
 *
 * $anahtar null verilirse önbellek boşaltılır; dbCacheTemizle() bunu
 * yapar ve her yazma işleminden sonra otomatik çağrılır.
 */
function dbCache($anahtar, callable $uret = null) {
    static $kutu = [];
    if ($anahtar === null) { $kutu = []; return null; }
    if (!array_key_exists($anahtar, $kutu)) {
        $kutu[$anahtar] = $uret();
    }
    return $kutu[$anahtar];
}

/** Önbelleği boşaltır. Yazma sonrası bayat veri okunmasını engeller. */
function dbCacheTemizle() {
    dbCache(null);
}

/**
 * Tablo/kolon adını doğrular ve ters tırnağa alır.
 *
 * Adlar her zaman kodda sabit yazılır, hiçbir zaman istekten gelmez.
 * Bu denetim, ileride yanlışlıkla dışarıdan bir ad geçirilirse
 * sorgunun oluşmasını engellemek için var.
 */
function dbAd($ad) {
    if (!is_string($ad) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $ad)) {
        dbFail('Gecersiz tablo/kolon adi.');
    }
    return '`' . $ad . '`';
}

/** $kosul dizisini "a = ? AND b IS NULL" biçimine çevirir. */
function dbKosul(array $kosul, array &$parametre) {
    $parcalar = [];
    foreach ($kosul as $kolon => $deger) {
        if ($deger === null) {
            $parcalar[] = dbAd($kolon) . ' IS NULL';
        } else {
            $parcalar[] = dbAd($kolon) . ' = ?';
            $parametre[] = $deger;
        }
    }
    return $parcalar ? implode(' AND ', $parcalar) : '1=0';
}

/**
 * Tek satır ekler, yeni id'yi döndürür.
 * AUTO_INCREMENT'i olmayan tablolarda (collections) dönen değer kullanılmaz.
 */
function dbEkle($tablo, array $alanlar) {
    if (!$alanlar) dbFail('dbEkle: alan verilmedi.');
    $kolonlar = array_map('dbAd', array_keys($alanlar));
    $yerler   = implode(', ', array_fill(0, count($alanlar), '?'));
    dbQuery('INSERT INTO ' . dbAd($tablo) . ' (' . implode(', ', $kolonlar) . ')'
          . ' VALUES (' . $yerler . ')', array_values($alanlar));
    dbCacheTemizle();
    return (int)db()->lastInsertId();
}

/** Koşula uyan satırları günceller, etkilenen satır sayısını döndürür. */
function dbGuncelle($tablo, array $alanlar, array $kosul) {
    if (!$alanlar) return 0;
    $atamalar = [];
    $parametre = [];
    foreach ($alanlar as $kolon => $deger) {
        $atamalar[] = dbAd($kolon) . ' = ?';
        $parametre[] = $deger;
    }
    $nerede = dbKosul($kosul, $parametre);
    $stmt = dbQuery('UPDATE ' . dbAd($tablo) . ' SET ' . implode(', ', $atamalar)
                  . ' WHERE ' . $nerede, $parametre);
    dbCacheTemizle();
    return $stmt->rowCount();
}

/** Koşula uyan satırları siler, silinen satır sayısını döndürür. */
function dbSil($tablo, array $kosul) {
    $parametre = [];
    $nerede = dbKosul($kosul, $parametre);
    $stmt = dbQuery('DELETE FROM ' . dbAd($tablo) . ' WHERE ' . $nerede, $parametre);
    dbCacheTemizle();
    return $stmt->rowCount();
}

/**
 * Tabloda tekil olacak bir slug üretir; çakışırsa sonuna -2, -3 ... ekler.
 *
 * JSON sürümünde slug tekilliği hiç denetlenmiyordu: aynı slug'a sahip
 * ikinci kaydı getProductBySlug() hiçbir zaman bulamadığı için o kayıt
 * sitede erişilemez oluyordu. Tablolarda slug UNIQUE olduğundan artık
 * tekilleştiriliyor; sessiz veri kaybı yerine -2 ekli bir slug oluşuyor.
 *
 * @param string   $tablo
 * @param string   $slug         İstenen slug
 * @param mixed    $haricDeger   Güncellemede kaydın kendisi sayılmasın diye
 * @param string   $kimlikKolon  Karşılaştırma kolonu (id ya da slug)
 */
function dbTekilSlug($tablo, $slug, $haricDeger = null, $kimlikKolon = 'id') {
    $aday = $slug;
    $i = 2;
    while (true) {
        $sql = 'SELECT COUNT(*) FROM ' . dbAd($tablo) . ' WHERE slug = ?';
        $parametre = [$aday];
        if ($haricDeger !== null) {
            $sql .= ' AND ' . dbAd($kimlikKolon) . ' <> ?';
            $parametre[] = $haricDeger;
        }
        if ((int)dbValue($sql, $parametre) === 0) return $aday;
        $aday = $slug . '-' . $i++;
    }
}

/**
 * Listenin sonuna eklemek için sıra değeri: en büyük sort_order + 1.
 * JSON sürümünde yeni kayıt dizinin sonuna ekleniyordu, aynı sonuç.
 */
function dbSiraSonu($tablo, array $kosul = []) {
    $parametre = [];
    $nerede = $kosul ? ' WHERE ' . dbKosul($kosul, $parametre) : '';
    return (int)dbValue('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM '
        . dbAd($tablo) . $nerede, $parametre);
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
