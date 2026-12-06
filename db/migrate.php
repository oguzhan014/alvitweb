<?php
// ============================================================
// ALVIT - JSON'dan MySQL'e tek seferlik aktarım
// ============================================================
// Yol haritası: notlar/mysql-gecis-raporu.md, Aşama 5
//
// KULLANIM (sadece komut satırı):
//   php db/migrate.php            -> KURU ÇALIŞMA: hiçbir şey yazmaz, denetler
//   php db/migrate.php --run      -> GERÇEK AKTARIM: tek transaction içinde yazar
//
// Geçiş tamamlanıp doğrulandıktan sonra bu dosya SİLİNİR.
// Branch geçmişinde kalır, gerekirse geri getirilir.
// ============================================================

// ---- Tarayıcıdan çalıştırılamaz ----
// .htaccess'teki "REQUEST_FILENAME -f" kuralı var olan dosyaları
// doğrudan servis ettiği için bu koruma şart.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../includes/db.php';

define('VERI_DIZINI', __DIR__ . '/../data/');
define('PROJE_KOKU',  __DIR__ . '/..');

$gercekAktarim = in_array('--run', $argv, true);

// ------------------------------------------------------------
// Yardımcılar
// ------------------------------------------------------------
$hatalar = [];
$uyarilar = [];

function baslik($metin) {
    echo PHP_EOL, str_repeat('=', 64), PHP_EOL, $metin, PHP_EOL, str_repeat('=', 64), PHP_EOL;
}

function satir($etiket, $deger) {
    printf("  %-44s %s" . PHP_EOL, $etiket, $deger);
}

function hata($metin) {
    global $hatalar;
    $hatalar[] = $metin;
    echo '  [HATA] ', $metin, PHP_EOL;
}

function uyari($metin) {
    global $uyarilar;
    $uyarilar[] = $metin;
    echo '  [UYARI] ', $metin, PHP_EOL;
}

function jsonOku($dosya) {
    $yol = VERI_DIZINI . $dosya;
    if (!file_exists($yol)) {
        hata($dosya . ' bulunamadi.');
        return [];
    }
    $veri = json_decode(file_get_contents($yol), true);
    if ($veri === null) {
        hata($dosya . ' cozulemedi: ' . json_last_error_msg());
        return [];
    }
    return $veri;
}

/** Diziyi JSON kolona yazılacak metne çevirir; boşsa '[]'. */
function jsonKolon($deger) {
    if (!is_array($deger)) $deger = [];
    return json_encode(array_values($deger), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** İlişkisel diziyi olduğu gibi JSON'a çevirir (anahtarları korur). */
function jsonNesne($deger) {
    if (!is_array($deger)) $deger = [];
    return json_encode($deger, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Kaynaktaki her alanın ya bir kolona ya da bilinçli atlananlar listesine
 * düştüğünü denetler.
 *
 * Bu denetim olmadığı için ilk aktarımda pages.json'daki 'blocks' ve
 * 'values' alanları sessizce düşmüştü. Artık haritaya eklenmemiş bir alan
 * aktarımı durdurur.
 *
 * @param string   $etiket    Hata metninde görünecek kaynak adı
 * @param array    $kayitlar  Denetlenecek kayıt listesi
 * @param string[] $tasinan   Bir kolona yazılan alanlar
 * @param string[] $atlanan   Bilinçli taşınmayan alanlar (gerekçe yorumda)
 */
function alanDenetimi($etiket, $kayitlar, $tasinan, $atlanan = []) {
    $bilinen = array_flip(array_merge($tasinan, $atlanan));
    $yabanci = [];
    foreach ($kayitlar as $kayit) {
        if (!is_array($kayit)) continue;
        foreach (array_keys($kayit) as $alan) {
            if (!isset($bilinen[$alan])) $yabanci[$alan] = true;
        }
    }
    if ($yabanci) {
        hata($etiket . ': haritada olmayan alan(lar) -> ' . implode(', ', array_keys($yabanci))
             . '. Kolon ekleyin veya bilincli atlananlara yazin, yoksa veri kaybolur.');
        return;
    }
    satir($etiket . ' alan haritasi', 'tam'
        . ($atlanan ? ' (' . count($atlanan) . ' alan bilincli atlandi)' : ''));
}

// ------------------------------------------------------------
// 1. KAYNAK VERİYİ OKU
// ------------------------------------------------------------
baslik($gercekAktarim ? 'ALVIT AKTARIM - GERCEK CALISMA' : 'ALVIT AKTARIM - KURU CALISMA (hicbir sey yazilmaz)');

$settings     = jsonOku('settings.json');
$categories   = jsonOku('categories.json');
$products     = jsonOku('products.json');
$collections  = jsonOku('collections.json');
$pages        = jsonOku('pages.json');
$kurumsal     = jsonOku('kurumsal.json');
$sliders      = jsonOku('sliders.json');
$certificates = jsonOku('certificates.json');
$messages     = jsonOku('messages.json');

// Kategorileri düz listeye aç: [id => ['parent_id'=>..,'sira'=>..,'veri'=>..]]
$duzKategoriler = [];
foreach (array_values($categories) as $i => $cat) {
    $duzKategoriler[(int)$cat['id']] = [
        'parent_id' => null,
        'sira'      => $i + 1,
        'veri'      => $cat,
    ];
    foreach (array_values($cat['subcategories'] ?? []) as $j => $sub) {
        $duzKategoriler[(int)$sub['id']] = [
            'parent_id' => (int)$cat['id'],
            'sira'      => $j + 1,
            'veri'      => $sub,
        ];
    }
}

echo PHP_EOL, 'KAYNAK SAYIMLAR', PHP_EOL;
satir('settings anahtar sayisi', count($settings));
satir('ana kategori', count($categories));
satir('alt kategori', count($duzKategoriler) - count($categories));
satir('urun', count($products));
satir('koleksiyon', count($collections));
satir('sayfa', count($pages));
satir('kurumsal kayit', count($kurumsal));
satir('kurumsal dokuman', array_sum(array_map(fn($k) => count($k['documents'] ?? []), $kurumsal)));
satir('kurumsal video', array_sum(array_map(fn($k) => count($k['videos'] ?? []), $kurumsal)));
satir('sertifika', count($certificates));
satir('slider', count($sliders));
satir('mesaj', count($messages));

// ------------------------------------------------------------
// 2. DENETİMLER
// ------------------------------------------------------------
baslik('DENETIMLER');

// -- settings
if (empty($settings['admin_pass']) || strpos($settings['admin_pass'], '$2y$') !== 0) {
    hata('settings.admin_pass bcrypt hash gibi gorunmuyor. Panele giris yapilamaz.');
} else {
    satir('admin_pass hash', 'gecerli (' . strlen($settings['admin_pass']) . ' karakter)');
}
if (!isset($settings['social']) || !is_array($settings['social'])) {
    uyari('settings.social bir nesne degil; bos JSON yazilacak.');
}

// -- her kaynak alaninin bir kolona dustugunu dogrula
$altKategoriler = [];
foreach ($categories as $cat) {
    foreach ($cat['subcategories'] ?? [] as $sub) $altKategoriler[] = $sub;
}
alanDenetimi('settings.json', [$settings], [
    'site_name','site_slogan','site_description','phone','email','address',
    'logo','logo_footer','social','footer_text','admin_user','admin_pass',
]);
alanDenetimi('categories.json (ana)', $categories, [
    'id','name','name_en','slug','image','description','order',
], [
    'subcategories', // ayri satirlara parent_id ile aciliyor
]);
alanDenetimi('categories.json (alt)', $altKategoriler, [
    'id','name','name_en','slug','image','description',
]);
alanDenetimi('products.json', $products, [
    'id','name','name_en','slug','code','category_id','subcategory_id',
    'features','features_en','palet','images','documents','featured',
    'spec_columns','spec_rows','source_url','highlights','attributes','collection',
]);
alanDenetimi('collections.json', array_values($collections), [
    'title','title_en','slug','image','source_url',
], [
    // count her istekte urunlerden hesaplaniyor (getCollections), saklanmiyor.
    // product_ids hicbir yerde okunmuyor; iliski products.collection_slug'ta.
    'count','product_ids',
]);
alanDenetimi('pages.json', $pages, [
    'id','title','title_en','slug','content','content_en','order','type','blocks','values',
]);
alanDenetimi('kurumsal.json', array_values($kurumsal), [
    'slug','type','source_url','documents','videos',
], [
    // title ve content pages.json'daki ayni slug'dan geliyor, pages kolonlarina
    // yaziliyor; kurumsal kopyasi kullanilmiyor (bkz. pages/page.php).
    'title','content',
]);
alanDenetimi('sliders.json', $sliders, [
    'id','title','title_en','subtitle','subtitle_en','image','link','active','order',
]);
alanDenetimi('certificates.json', $certificates, [
    'id','name','category','file',
]);
alanDenetimi('messages.json', $messages, [
    'id','name','email','subject','message','date','read',
]);

// -- kategori id / slug tekilligi
$katSlug = [];
foreach ($duzKategoriler as $id => $k) {
    $s = $k['veri']['slug'] ?? '';
    if ($s === '') { hata('Kategori #' . $id . ' slug bos.'); continue; }
    if (isset($katSlug[$s])) hata('Kategori slug tekrari: "' . $s . '" (#' . $katSlug[$s] . ' ve #' . $id . ')');
    $katSlug[$s] = $id;
}
satir('kategori id tekrari', 'yok (dizi anahtari zaten tekil)');
satir('kategori slug tekrari', count($katSlug) === count($duzKategoriler) ? 'yok' : 'VAR');

// -- urun id / slug tekilligi ve FK butunlugu
$urunId = [];
$urunSlug = [];
$fkHata = 0;
foreach ($products as $p) {
    $id = (int)$p['id'];
    if (isset($urunId[$id])) hata('Urun id tekrari: #' . $id);
    $urunId[$id] = true;

    $s = $p['slug'] ?? '';
    if ($s === '') hata('Urun #' . $id . ' slug bos.');
    elseif (isset($urunSlug[$s])) hata('Urun slug tekrari: "' . $s . '"');
    else $urunSlug[$s] = $id;

    $cid = (int)($p['category_id'] ?? 0);
    if (!isset($duzKategoriler[$cid]) || $duzKategoriler[$cid]['parent_id'] !== null) {
        hata('Urun #' . $id . ' gecersiz category_id=' . $cid . ' (ana kategori degil).');
        $fkHata++;
    }

    $sid = $p['subcategory_id'] ?? null;
    if ($sid) {
        $sid = (int)$sid;
        if (!isset($duzKategoriler[$sid])) {
            hata('Urun #' . $id . ' gecersiz subcategory_id=' . $sid);
            $fkHata++;
        } elseif ($duzKategoriler[$sid]['parent_id'] !== $cid) {
            hata('Urun #' . $id . ' tutarsiz: subcategory_id=' . $sid
                 . ' ust kategorisi ' . $duzKategoriler[$sid]['parent_id']
                 . ', ama category_id=' . $cid);
            $fkHata++;
        }
    }

    $col = $p['collection'] ?? '';
    if ($col !== '' && !isset($collections[$col])) {
        hata('Urun #' . $id . ' olmayan koleksiyona bagli: "' . $col . '"');
        $fkHata++;
    }
}
satir('urun id tekrari', count($urunId) === count($products) ? 'yok' : 'VAR');
satir('urun slug tekrari', count($urunSlug) === count($products) ? 'yok' : 'VAR');
satir('foreign key ihlali', $fkHata === 0 ? 'yok' : $fkHata . ' adet');
satir('en buyuk urun id', $products ? max(array_keys($urunId)) : 0);
satir('en buyuk kategori id', $duzKategoriler ? max(array_keys($duzKategoriler)) : 0);

// -- sayfa slug tekilligi ve kurumsal eslesmesi
$sayfaSlug = [];
foreach ($pages as $pg) {
    $s = $pg['slug'] ?? '';
    if (isset($sayfaSlug[$s])) hata('Sayfa slug tekrari: "' . $s . '"');
    $sayfaSlug[$s] = true;
}
$eslesmeyen = array_diff(array_keys($kurumsal), array_keys($sayfaSlug));
if ($eslesmeyen) {
    hata('kurumsal.json anahtari pages.json icinde yok: ' . implode(', ', $eslesmeyen));
} else {
    satir('kurumsal -> pages eslesmesi', 'tam (' . count($kurumsal) . '/' . count($kurumsal) . ')');
}

// -- diskteki dosya referanslari (uyari seviyesinde)
$eksikGorsel = 0;
foreach ($products as $p) {
    foreach ($p['images'] ?? [] as $img) {
        if ($img && !file_exists(PROJE_KOKU . '/assets/images/products/' . $img)) $eksikGorsel++;
    }
}
$eksikDok = 0;
foreach ($products as $p) {
    foreach ($p['documents'] ?? [] as $d) {
        if (!empty($d['file']) && !file_exists(PROJE_KOKU . '/' . $d['file'])) $eksikDok++;
    }
}
foreach ($kurumsal as $k) {
    foreach ($k['documents'] ?? [] as $d) {
        if (!empty($d['file']) && !file_exists(PROJE_KOKU . '/' . $d['file'])) $eksikDok++;
    }
}
if ($eksikGorsel) uyari($eksikGorsel . ' urun gorseli diskte yok.');
if ($eksikDok)    uyari($eksikDok . ' dokuman diskte yok.');
satir('eksik gorsel', $eksikGorsel);
satir('eksik dokuman', $eksikDok);

// ------------------------------------------------------------
// 3. KURU ÇALIŞMA BURADA BİTER
// ------------------------------------------------------------
baslik('SONUC');
satir('hata', count($hatalar));
satir('uyari', count($uyarilar));

if ($hatalar) {
    echo PHP_EOL, 'Hatalar giderilmeden aktarim yapilmamali.', PHP_EOL;
    exit(1);
}

if (!$gercekAktarim) {
    echo PHP_EOL, 'Kuru calisma tamam. Gercek aktarim icin:', PHP_EOL;
    echo '    php db/migrate.php --run', PHP_EOL, PHP_EOL;
    exit(0);
}

// ------------------------------------------------------------
// 4. GERÇEK AKTARIM - tek transaction
// ------------------------------------------------------------
baslik('AKTARIM BASLIYOR');

$pdo = db();

// Hedef tablolar bos mu? Ustune yazmayi engelle.
foreach (['settings','categories','collections','products','pages','sliders','certificates','messages'] as $t) {
    $n = (int)$pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
    if ($n > 0) {
        echo PHP_EOL, 'HATA: "', $t, '" tablosunda zaten ', $n, ' satir var.', PHP_EOL;
        echo 'Aktarim bos semaya yapilmalidir. Once semayi yeniden kurun:', PHP_EOL;
        echo '    mysql -u root -e "DROP DATABASE alvit"', PHP_EOL;
        echo '    mysql -u root < db/schema.sql', PHP_EOL;
        exit(1);
    }
}

$yazilan = [];

dbTransaction(function (PDO $pdo) use (
    $settings, $categories, $duzKategoriler, $products, $collections,
    $pages, $kurumsal, $sliders, $certificates, $messages, &$yazilan
) {
    // -- 1. settings (tek satir)
    $pdo->prepare(
        'INSERT INTO settings
         (id, site_name, site_slogan, site_description, phone, email, address,
          logo, logo_footer, footer_text, admin_user, admin_pass, social)
         VALUES (1,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $settings['site_name'] ?? '',
        $settings['site_slogan'] ?? '',
        $settings['site_description'] ?? '',
        $settings['phone'] ?? '',
        $settings['email'] ?? '',
        $settings['address'] ?? '',
        $settings['logo'] ?? '',
        $settings['logo_footer'] ?? '',
        $settings['footer_text'] ?? '',
        $settings['admin_user'] ?? '',
        $settings['admin_pass'] ?? '',
        jsonNesne($settings['social'] ?? []),
    ]);
    $yazilan['settings'] = 1;

    // -- 2. categories: once ana kategoriler, sonra altlar (FK sirasi)
    $katEkle = $pdo->prepare(
        'INSERT INTO categories
         (id, parent_id, name, name_en, slug, image, description, sort_order)
         VALUES (?,?,?,?,?,?,?,?)'
    );
    $anaSayi = 0; $altSayi = 0;
    foreach ($duzKategoriler as $id => $k) {
        if ($k['parent_id'] !== null) continue;
        $v = $k['veri'];
        $katEkle->execute([$id, null, $v['name'], $v['name_en'] ?? '', $v['slug'],
                           $v['image'] ?? '', $v['description'] ?? '', $k['sira']]);
        $anaSayi++;
    }
    foreach ($duzKategoriler as $id => $k) {
        if ($k['parent_id'] === null) continue;
        $v = $k['veri'];
        $katEkle->execute([$id, $k['parent_id'], $v['name'], $v['name_en'] ?? '', $v['slug'],
                           $v['image'] ?? '', $v['description'] ?? '', $k['sira']]);
        $altSayi++;
    }
    $yazilan['categories'] = $anaSayi + $altSayi;
    $yazilan['categories_ana'] = $anaSayi;
    $yazilan['categories_alt'] = $altSayi;

    // -- 3. collections (products FK'si buna bagli, once gelmeli)
    $kolEkle = $pdo->prepare(
        'INSERT INTO collections (slug, title, title_en, image, source_url, sort_order)
         VALUES (?,?,?,?,?,?)'
    );
    $i = 0;
    foreach ($collections as $slug => $c) {
        $kolEkle->execute([$slug, $c['title'] ?? '', $c['title_en'] ?? '',
                           $c['image'] ?? '', $c['source_url'] ?? null, ++$i]);
    }
    $yazilan['collections'] = $i;

    // -- 4. products
    $urunEkle = $pdo->prepare(
        'INSERT INTO products
         (id, name, name_en, slug, code, category_id, subcategory_id,
          features, features_en, palet, featured, collection_slug, source_url,
          images, documents, highlights, attributes, spec_columns, spec_rows)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    foreach ($products as $p) {
        $kol = $p['collection'] ?? '';
        $urunEkle->execute([
            (int)$p['id'],
            $p['name'],
            $p['name_en'] ?? '',
            $p['slug'],
            $p['code'] ?? '',
            (int)$p['category_id'],
            !empty($p['subcategory_id']) ? (int)$p['subcategory_id'] : null,
            $p['features'] ?? '',
            $p['features_en'] ?? '',
            $p['palet'] ?? '',
            !empty($p['featured']) ? 1 : 0,
            $kol !== '' ? $kol : null,
            $p['source_url'] ?? null,
            jsonKolon($p['images'] ?? []),
            jsonKolon($p['documents'] ?? []),
            jsonKolon($p['highlights'] ?? []),
            jsonKolon($p['attributes'] ?? []),
            jsonKolon($p['spec_columns'] ?? []),
            jsonKolon($p['spec_rows'] ?? []),
        ]);
    }
    $yazilan['products'] = count($products);

    // -- 5. pages (kurumsal.json slug uzerinden birlestiriliyor)
    $sayfaEkle = $pdo->prepare(
        'INSERT INTO pages
         (id, slug, title, title_en, content, content_en, type, sort_order,
          source_url, documents, videos, `blocks`, `values`)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $dokToplam = 0; $vidToplam = 0;
    foreach (array_values($pages) as $i => $pg) {
        $k = $kurumsal[$pg['slug']] ?? [];
        $dok = $k['documents'] ?? [];
        $vid = $k['videos'] ?? [];
        $dokToplam += count($dok);
        $vidToplam += count($vid);
        $sayfaEkle->execute([
            (int)$pg['id'],
            $pg['slug'],
            $pg['title'] ?? '',
            $pg['title_en'] ?? '',
            $pg['content'] ?? null,
            $pg['content_en'] ?? null,
            $pg['type'] ?? 'text',
            $i + 1,
            $k['source_url'] ?? ($pg['source_url'] ?? null),
            jsonKolon($dok),
            jsonKolon($vid),
            jsonKolon($pg['blocks'] ?? []),
            jsonKolon($pg['values'] ?? []),
        ]);
    }
    $yazilan['pages'] = count($pages);
    $yazilan['pages_blok'] = array_sum(array_map(fn($p) => count($p['blocks'] ?? []), $pages));
    $yazilan['pages_deger'] = array_sum(array_map(fn($p) => count($p['values'] ?? []), $pages));
    $yazilan['pages_dokuman'] = $dokToplam;
    $yazilan['pages_video'] = $vidToplam;

    // -- 6. sliders
    $slEkle = $pdo->prepare(
        'INSERT INTO sliders
         (id, title, title_en, subtitle, subtitle_en, image, link, active, sort_order)
         VALUES (?,?,?,?,?,?,?,?,?)'
    );
    foreach (array_values($sliders) as $i => $s) {
        $slEkle->execute([
            (int)$s['id'], $s['title'] ?? '', $s['title_en'] ?? '',
            $s['subtitle'] ?? '', $s['subtitle_en'] ?? '',
            $s['image'] ?? '', $s['link'] ?? '',
            !empty($s['active']) ? 1 : 0, $i + 1,
        ]);
    }
    $yazilan['sliders'] = count($sliders);

    // -- 7. certificates ('order' alani yoktu, sira indeksten)
    $seEkle = $pdo->prepare(
        'INSERT INTO certificates (id, name, category, file, sort_order) VALUES (?,?,?,?,?)'
    );
    foreach (array_values($certificates) as $i => $c) {
        $seEkle->execute([(int)$c['id'], $c['name'], $c['category'] ?? '', $c['file'] ?? '', $i + 1]);
    }
    $yazilan['certificates'] = count($certificates);

    // -- 8. messages
    $meEkle = $pdo->prepare(
        'INSERT INTO messages (id, name, email, subject, message, created_at, is_read)
         VALUES (?,?,?,?,?,?,?)'
    );
    foreach ($messages as $m) {
        $meEkle->execute([
            (int)$m['id'], $m['name'] ?? '', $m['email'] ?? '',
            $m['subject'] ?? '', $m['message'] ?? '',
            $m['date'] ?? date('Y-m-d H:i:s'),
            !empty($m['read']) ? 1 : 0,
        ]);
    }
    $yazilan['messages'] = count($messages);
});

// AUTO_INCREMENT degerlerini sabitle (ID geri kullanimini onler)
$pdo->exec('ALTER TABLE products     AUTO_INCREMENT = 228');
$pdo->exec('ALTER TABLE categories   AUTO_INCREMENT = 407');
$pdo->exec('ALTER TABLE pages        AUTO_INCREMENT = 11');
$pdo->exec('ALTER TABLE sliders      AUTO_INCREMENT = 4');
$pdo->exec('ALTER TABLE certificates AUTO_INCREMENT = 13');

baslik('AKTARIM TAMAM - YAZILAN SATIRLAR');
foreach ($yazilan as $ad => $n) satir($ad, $n);

echo PHP_EOL, 'Simdi dogrulama: php db/verify.php', PHP_EOL, PHP_EOL;
