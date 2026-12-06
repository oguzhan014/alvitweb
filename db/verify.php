<?php
// ============================================================
// ALVIT - Aktarim sonrasi dogrulama
// ============================================================
// Yol haritasi: notlar/mysql-gecis-raporu.md, Asama 6
//
// MySQL'deki veriyi JSON kaynagiyla karsilastirir. JSON dosyalari
// hala yerinde oldugu icin karsilastirma "beklenen degere" degil
// dogrudan kaynaga karsi yapilir - en guclu dogrulama budur.
//
// KULLANIM:  php db/verify.php
// ============================================================

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/../includes/db.php';

define('VERI_DIZINI', __DIR__ . '/../data/');
define('PROJE_KOKU',  __DIR__ . '/..');

$gecen = 0; $kalan = 0;

function jsonOku($d) {
    $y = VERI_DIZINI . $d;
    return file_exists($y) ? (json_decode(file_get_contents($y), true) ?: []) : [];
}

function baslik($m) {
    echo PHP_EOL, str_repeat('-', 68), PHP_EOL, $m, PHP_EOL, str_repeat('-', 68), PHP_EOL;
}

/** Tek bir kontrolu raporlar. */
function kontrol($ad, $beklenen, $bulunan) {
    global $gecen, $kalan;
    $ok = ($beklenen === $bulunan);
    $ok ? $gecen++ : $kalan++;
    printf("  %-42s %-12s %-12s %s" . PHP_EOL,
        substr($ad, 0, 42),
        is_bool($beklenen) ? ($beklenen ? 'evet' : 'hayir') : (string)$beklenen,
        is_bool($bulunan)  ? ($bulunan  ? 'evet' : 'hayir') : (string)$bulunan,
        $ok ? 'GECTI' : '*** KALDI ***');
}

printf("  %-42s %-12s %-12s %s" . PHP_EOL, 'KONTROL', 'BEKLENEN', 'BULUNAN', 'SONUC');

// ------------------------------------------------------------
baslik('1. SAYIM KONTROLLERI');
// ------------------------------------------------------------
$categories = jsonOku('categories.json');
$products   = jsonOku('products.json');
$pages      = jsonOku('pages.json');
$kurumsal   = jsonOku('kurumsal.json');
$sayi = fn($t) => (int)dbValue('SELECT COUNT(*) FROM `' . $t . '`');

$altSayi = array_sum(array_map(fn($c) => count($c['subcategories'] ?? []), $categories));

kontrol('urun',              count($products),              $sayi('products'));
kontrol('ana kategori',      count($categories),            (int)dbValue('SELECT COUNT(*) FROM categories WHERE parent_id IS NULL'));
kontrol('alt kategori',      $altSayi,                      (int)dbValue('SELECT COUNT(*) FROM categories WHERE parent_id IS NOT NULL'));
kontrol('koleksiyon',        count(jsonOku('collections.json')), $sayi('collections'));
kontrol('sayfa',             count($pages),                 $sayi('pages'));
kontrol('sertifika',         count(jsonOku('certificates.json')), $sayi('certificates'));
kontrol('slider',            count(jsonOku('sliders.json')), $sayi('sliders'));
kontrol('mesaj',             count(jsonOku('messages.json')), $sayi('messages'));
kontrol('ayar satiri',       1,                             $sayi('settings'));

$dokJson = array_sum(array_map(fn($k) => count($k['documents'] ?? []), $kurumsal));
$vidJson = array_sum(array_map(fn($k) => count($k['videos'] ?? []), $kurumsal));
$dokDb = 0; $vidDb = 0;
foreach (dbAll('SELECT documents, videos FROM pages') as $r) {
    $dokDb += count(dbJsonDecode($r['documents']));
    $vidDb += count(dbJsonDecode($r['videos']));
}
kontrol('kurumsal dokuman', $dokJson, $dokDb);
kontrol('kurumsal video',   $vidJson, $vidDb);

// vizyon-misyon sayfasindaki bloklar/degerler ilk aktarimda sessizce
// dusmustu; bu kontrol icerigi slug bazinda birebir karsilastirir.
$blokJson = 0; $degerJson = 0;
foreach ($pages as $pg) {
    $blokJson  += count($pg['blocks'] ?? []);
    $degerJson += count($pg['values'] ?? []);
}
$blokDb = 0; $degerDb = 0; $icerikFark = 0;
$kaynakSayfa = [];
foreach ($pages as $pg) $kaynakSayfa[$pg['slug']] = $pg;
foreach (dbAll('SELECT slug, `blocks`, `values` FROM pages') as $r) {
    $bl = dbJsonDecode($r['blocks']);
    $dg = dbJsonDecode($r['values']);
    $blokDb  += count($bl);
    $degerDb += count($dg);
    $kaynak = $kaynakSayfa[$r['slug']] ?? [];
    $esle = fn($a, $b) => json_encode(array_values($a), JSON_UNESCAPED_UNICODE)
                       === json_encode(array_values($b), JSON_UNESCAPED_UNICODE);
    if (!$esle($kaynak['blocks'] ?? [], $bl))  $icerikFark++;
    if (!$esle($kaynak['values'] ?? [], $dg)) $icerikFark++;
}
kontrol('sayfa bloklari', $blokJson, $blokDb);
kontrol('sayfa deger kartlari', $degerJson, $degerDb);
kontrol('blok/deger icerik farki', 0, $icerikFark);

// ------------------------------------------------------------
baslik('2. BUTUNLUK KONTROLLERI');
// ------------------------------------------------------------
kontrol('tekrar eden urun slug',     0, (int)dbValue('SELECT COUNT(*) FROM (SELECT slug FROM products GROUP BY slug HAVING COUNT(*)>1) x'));
kontrol('tekrar eden kategori slug', 0, (int)dbValue('SELECT COUNT(*) FROM (SELECT slug FROM categories GROUP BY slug HAVING COUNT(*)>1) x'));
kontrol('oksuz category_id',         0, (int)dbValue('SELECT COUNT(*) FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE c.id IS NULL'));
kontrol('oksuz subcategory_id',      0, (int)dbValue('SELECT COUNT(*) FROM products p LEFT JOIN categories c ON c.id=p.subcategory_id WHERE p.subcategory_id IS NOT NULL AND c.id IS NULL'));
kontrol('tutarsiz alt kategori',     0, (int)dbValue('SELECT COUNT(*) FROM products p JOIN categories s ON s.id=p.subcategory_id WHERE s.parent_id <> p.category_id'));
kontrol('oksuz collection_slug',     0, (int)dbValue('SELECT COUNT(*) FROM products p LEFT JOIN collections k ON k.slug=p.collection_slug WHERE p.collection_slug IS NOT NULL AND k.slug IS NULL'));

$hash = (string)dbValue('SELECT admin_pass FROM settings WHERE id=1');
kontrol('admin_pass bcrypt', true, strpos($hash, '$2y$') === 0 && strlen($hash) === 60);
$settingsJson = jsonOku('settings.json');
kontrol('admin_pass kaynakla ayni', true, $hash === ($settingsJson['admin_pass'] ?? ''));

$social = dbJsonDecode(dbValue('SELECT social FROM settings WHERE id=1'));
kontrol('social linki sayisi', count($settingsJson['social'] ?? []), count($social));

// JSON kolonlarin tamami cozulebiliyor mu
$bozuk = 0;
foreach (dbAll('SELECT id, images, documents, highlights, attributes, spec_columns, spec_rows FROM products') as $r) {
    foreach (['images','documents','highlights','attributes','spec_columns','spec_rows'] as $k) {
        if ($r[$k] !== null && json_decode($r[$k], true) === null) $bozuk++;
    }
}
kontrol('cozulemeyen JSON kolon', 0, $bozuk);

// AUTO_INCREMENT degerleri
$ai = function ($tablo) {
    return (int)dbValue(
        'SELECT AUTO_INCREMENT FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$tablo]);
};
kontrol('products AUTO_INCREMENT',   228, $ai('products'));
kontrol('categories AUTO_INCREMENT', 407, $ai('categories'));

// ------------------------------------------------------------
baslik('3. ALAN BAZLI KARSILASTIRMA (urun urun)');
// ------------------------------------------------------------
$dbUrun = [];
foreach (dbAll('SELECT * FROM products') as $r) $dbUrun[(int)$r['id']] = $r;

$farkli = 0; $ornek = [];
foreach ($products as $p) {
    $id = (int)$p['id'];
    if (!isset($dbUrun[$id])) { $farkli++; $ornek[] = "#$id DB'de yok"; continue; }
    $d = $dbUrun[$id];
    $kars = [
        'name'        => [$p['name'], $d['name']],
        'name_en'     => [$p['name_en'] ?? '', $d['name_en']],
        'slug'        => [$p['slug'], $d['slug']],
        'code'        => [$p['code'] ?? '', $d['code']],
        'features'    => [$p['features'] ?? '', $d['features']],
        'features_en' => [$p['features_en'] ?? '', $d['features_en']],
        'palet'       => [$p['palet'] ?? '', $d['palet']],
        'category_id' => [(int)$p['category_id'], (int)$d['category_id']],
        'featured'    => [!empty($p['featured']) ? 1 : 0, (int)$d['featured']],
    ];
    foreach ($kars as $alan => [$a, $b]) {
        if ($a !== $b) { $farkli++; if (count($ornek) < 5) $ornek[] = "#$id $alan: '$a' != '$b'"; }
    }
    foreach (['images','documents','highlights','attributes','spec_columns','spec_rows'] as $alan) {
        $a = array_values($p[$alan] ?? []);
        $b = dbJsonDecode($d[$alan]);
        if ($a != $b) { $farkli++; if (count($ornek) < 5) $ornek[] = "#$id $alan farkli"; }
    }
}
kontrol('urun alanlarinda fark', 0, $farkli);
foreach ($ornek as $o) echo '      ornek: ', $o, PHP_EOL;

// ------------------------------------------------------------
baslik('4. TURKCE KARAKTER KONTROLU');
// ------------------------------------------------------------
$trHarf = ['ş','ğ','ı','İ','ö','ç','ü','Ş','Ğ','Ö','Ç','Ü'];
$trKayit = 0; $trBozuk = 0;
foreach ($products as $p) {
    $kaynak = $p['name'];
    $varMi = false;
    foreach ($trHarf as $h) { if (mb_strpos($kaynak, $h) !== false) { $varMi = true; break; } }
    if (!$varMi) continue;
    $trKayit++;
    if (!isset($dbUrun[(int)$p['id']]) || $dbUrun[(int)$p['id']]['name'] !== $kaynak) $trBozuk++;
}
kontrol('turkce karakterli urun', $trKayit, $trKayit);
kontrol('bozulan turkce kayit', 0, $trBozuk);

$ornekAd = dbValue("SELECT name FROM categories WHERE id = 1");
echo '      kategori #1 adi: ', $ornekAd, PHP_EOL;
echo '      DB karakter seti: ',
     dbValue("SELECT CONCAT(@@character_set_database,' / ',@@collation_database)"), PHP_EOL;

// ------------------------------------------------------------
baslik('5. SIRALAMA KONTROLU');
// ------------------------------------------------------------
$beklenenAna = implode(',', array_map(fn($c) => $c['id'], $categories));
$bulunanAna  = implode(',', array_column(
    dbAll('SELECT id FROM categories WHERE parent_id IS NULL ORDER BY sort_order'), 'id'));
kontrol('ana kategori sirasi', $beklenenAna, $bulunanAna);

$sirHata = 0;
foreach ($categories as $c) {
    $bek = implode(',', array_map(fn($s) => $s['id'], $c['subcategories'] ?? []));
    $bul = implode(',', array_column(
        dbAll('SELECT id FROM categories WHERE parent_id = ? ORDER BY sort_order', [$c['id']]), 'id'));
    if ($bek !== $bul) {
        $sirHata++;
        echo '      kategori #', $c['id'], ' beklenen [', $bek, '] bulunan [', $bul, ']', PHP_EOL;
    }
}
kontrol('alt kategori sirasi bozuk', 0, $sirHata);

$bekSl = implode(',', array_column(jsonOku('sliders.json'), 'id'));
$bulSl = implode(',', array_column(dbAll('SELECT id FROM sliders ORDER BY sort_order'), 'id'));
kontrol('slider sirasi', $bekSl, $bulSl);

$bekSf = implode(',', array_column($pages, 'id'));
$bulSf = implode(',', array_column(dbAll('SELECT id FROM pages ORDER BY sort_order'), 'id'));
kontrol('sayfa sirasi', $bekSf, $bulSf);

// ------------------------------------------------------------
baslik('6. DOSYA REFERANSLARI');
// ------------------------------------------------------------
$eksikG = 0; $eksikD = 0;
foreach (dbAll('SELECT images, documents FROM products') as $r) {
    foreach (dbJsonDecode($r['images']) as $img) {
        if ($img && !file_exists(PROJE_KOKU . '/assets/images/products/' . $img)) $eksikG++;
    }
    foreach (dbJsonDecode($r['documents']) as $d) {
        if (!empty($d['file']) && !file_exists(PROJE_KOKU . '/' . $d['file'])) $eksikD++;
    }
}
foreach (dbAll('SELECT documents FROM pages') as $r) {
    foreach (dbJsonDecode($r['documents']) as $d) {
        if (!empty($d['file']) && !file_exists(PROJE_KOKU . '/' . $d['file'])) $eksikD++;
    }
}
kontrol('diskte olmayan gorsel',  0, $eksikG);
kontrol('diskte olmayan dokuman', 0, $eksikD);

// ------------------------------------------------------------
baslik('SONUC');
// ------------------------------------------------------------
echo '  GECEN: ', $gecen, '   KALAN: ', $kalan, PHP_EOL, PHP_EOL;
if ($kalan > 0) {
    echo '  Butun kontroller gecmeden canliya alinmamali.', PHP_EOL, PHP_EOL;
    exit(1);
}
echo '  Tum kontroller gecti.', PHP_EOL, PHP_EOL;
