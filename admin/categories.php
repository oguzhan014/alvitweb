<?php
// ============================================================
// ADMIN - Kategori ve Alt Kategori Yönetimi
// ============================================================
if (!defined('ADMIN_ENTRY')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/layout.php';

$categories  = getCategories();
$allProducts = getProducts();
$message     = '';

// ------------------------------------------------------------
// YARDIMCILAR
// ------------------------------------------------------------

/** Alt kategoriye bağlı ürün sayısı. */
function catSubProductCount($subId, $products) {
    $n = 0;
    foreach ($products as $p) {
        if (!empty($p['subcategory_id']) && $p['subcategory_id'] == $subId) $n++;
    }
    return $n;
}

/** Ana kategoriye doğrudan ya da alt kategorileri üzerinden bağlı ürün sayısı. */
function catProductCount($cat, $products) {
    $subIds = [];
    foreach ($cat['subcategories'] ?? [] as $s) $subIds[] = $s['id'];
    $n = 0;
    foreach ($products as $p) {
        if ($p['category_id'] == $cat['id']) { $n++; continue; }
        if (!empty($p['subcategory_id']) && in_array($p['subcategory_id'], $subIds)) $n++;
    }
    return $n;
}

// NOT: catUsedIds / catNextMainId / catNextSubId kaldirildi. Kategori
// id'leri artik AUTO_INCREMENT'ten geliyor; elle id uretmek hem gereksiz
// hem de iki editor ayni anda eklerse ayni id'yi verebiliyordu.
// catUniqueSlug de kaldirildi; yerine tabloya bakan dbTekilSlug() kullaniliyor
// (bayat diziye degil gercek kayitlara bakar, slug kolonu UNIQUE).

/** İşlem engellendiğinde uyarı koduyla listeye döner. */
function catBlock($code, $n = 0) {
    header('Location: /admin/categories?msg=' . urlencode($code) . '&n=' . (int)$n);
    exit;
}

/**
 * Bir seviyedeki sort_order değerlerini 1..n olarak yeniden numaralandırır.
 *
 * JSON sürümündeki catResequence() dizideki fiziksel sırayı 'order' alanına
 * yazıyordu; bunun veritabanı karşılığı budur. Silme ve taşımadan sonra
 * sırada boşluk kalmasın diye çağrılır.
 *
 * @param int|null $ustId null ise ana kategoriler, değilse o üstün altları
 */
function catSiraYenile($ustId = null) {
    $satirlar = $ustId === null
        ? dbAll('SELECT id FROM categories WHERE parent_id IS NULL ORDER BY sort_order, id')
        : dbAll('SELECT id FROM categories WHERE parent_id = ? ORDER BY sort_order, id', [$ustId]);
    $i = 1;
    foreach ($satirlar as $r) {
        dbGuncelle('categories', ['sort_order' => $i++], ['id' => (int)$r['id']]);
    }
}

/** Kaydın üst kategori id'sini döndürür; ana kategoride null. */
function catUstId($id) {
    $r = dbRow('SELECT parent_id FROM categories WHERE id = ?', [(int)$id]);
    if (!$r) return false;
    return $r['parent_id'] !== null ? (int)$r['parent_id'] : null;
}

// ------------------------------------------------------------
// SİL  (yalnızca POST; CSRF kontrolü admin/index.php'de yapılır)
// İçinde ürün ya da alt kategori varsa silme engellenir.
// ------------------------------------------------------------
if (preg_match('#/categories/delete/(\d+)$#', $adminUri, $m)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') catBlock('method');
    $delId = (int)$m[1];
    $ustId = catUstId($delId);
    if ($ustId === false) catBlock('notfound');

    // Denetimler transaction'dan ONCE: catBlock() exit cagiriyor, transaction
    // icinde cagrilsa commit atlanirdi.
    if ($ustId === null) {
        // Ana kategori: once alt kategori, sonra urun kontrolu (eski sirayla)
        $altSayi = (int)dbValue('SELECT COUNT(*) FROM categories WHERE parent_id = ?', [$delId]);
        if ($altSayi > 0) catBlock('blocked_subs', $altSayi);
        $n = (int)dbValue('SELECT COUNT(*) FROM products WHERE category_id = ?', [$delId]);
        if ($n > 0) catBlock('blocked_products', $n);
    } else {
        $n = (int)dbValue('SELECT COUNT(*) FROM products WHERE subcategory_id = ?', [$delId]);
        if ($n > 0) catBlock('blocked_products', $n);
    }

    dbTransaction(function () use ($delId, $ustId) {
        dbSil('categories', ['id' => $delId]);
        catSiraYenile($ustId);
    });
    adminRedirect('/admin/categories', 'deleted');
}

// ------------------------------------------------------------
// SIRALA  (yukarı / aşağı) - dizideki fiziksel sırayı değiştirir
// ------------------------------------------------------------
if (preg_match('#/categories/move/(\d+)/(up|down)$#', $adminUri, $m)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') catBlock('method');
    $moveId = (int)$m[1];
    $step   = $m[2] === 'up' ? -1 : 1;
    $ustId  = catUstId($moveId);
    if ($ustId === false) catBlock('notfound');

    // Ayni seviyedeki kardesler, gorunum sirasiyla
    $kardesler = $ustId === null
        ? dbAll('SELECT id FROM categories WHERE parent_id IS NULL ORDER BY sort_order, id')
        : dbAll('SELECT id FROM categories WHERE parent_id = ? ORDER BY sort_order, id', [$ustId]);
    $sira = array_map(fn($r) => (int)$r['id'], $kardesler);

    $i = array_search($moveId, $sira, true);
    $j = $i + $step;
    // Listenin ucundaysa yer degistirmiyor; JSON surumu de sessizce
    // ayni sirayi geri yaziyordu.
    if ($i !== false && $j >= 0 && $j < count($sira)) {
        $tmp = $sira[$i]; $sira[$i] = $sira[$j]; $sira[$j] = $tmp;
    }

    dbTransaction(function () use ($sira) {
        $n = 1;
        foreach ($sira as $catId) {
            dbGuncelle('categories', ['sort_order' => $n++], ['id' => $catId]);
        }
    });
    adminRedirect('/admin/categories', 'moved');
}

// ------------------------------------------------------------
// KAYDET (ekle / güncelle)
// ------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post = cleanPostText($_POST);

    $id        = (isset($post['id']) && $post['id'] !== '') ? (int)$post['id'] : null;
    $name      = trim($post['name'] ?? '');
    $nameEn    = trim($post['name_en'] ?? '');
    $descr     = trim($post['description'] ?? '');
    $slugInput = trim($post['slug'] ?? '');
    $parentId  = (isset($post['parent_id']) && $post['parent_id'] !== '') ? (int)$post['parent_id'] : null;

    if ($name === '') {
        adminRedirect($id ? '/admin/categories/edit/' . $id : '/admin/categories/add', 'noname');
    }

    $slug = slugify($slugInput !== '' ? $slugInput : $name);
    if ($slug === '') $slug = 'kategori';
    // categories.slug UNIQUE; cakisirsa -2, -3 ... ekleniyor
    $slug = dbTekilSlug('categories', $slug, $id);

    // Görsel yükleme
    $image = '';
    if (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $uploaded = uploadImage($_FILES['image'], 'categories');
        if ($uploaded) $image = 'assets/images/categories/' . $uploaded;
    }

    /** Hedef üst kategori gerçekten var olan bir ana kategori mi? */
    $ustGecerli = fn($ust) => (int)dbValue(
        'SELECT COUNT(*) FROM categories WHERE id = ? AND parent_id IS NULL', [$ust]) === 1;

    if ($id) {
        // ---- GÜNCELLE ----
        $eskiUst = catUstId($id);
        if ($eskiUst === false) catBlock('notfound');

        // Denetimlerin tamami transaction'dan once; catBlock() exit cagiriyor.
        $konumDegisti = ($parentId !== $eskiUst);
        if ($konumDegisti) {
            if ($parentId === (int)$id) catBlock('self_parent');
            if ($eskiUst === null) {
                // Ana kategori alta tasiniyor: altinda kayit varsa engelle
                // (iki kademeden derin agac desteklenmiyor)
                $altSayi = (int)dbValue(
                    'SELECT COUNT(*) FROM categories WHERE parent_id = ?', [$id]);
                if ($altSayi > 0) catBlock('parent_has_subs', $altSayi);
            }
            if ($parentId !== null && !$ustGecerli($parentId)) catBlock('notfound');
        }

        $alanlar = [
            'name'        => $name,
            'name_en'     => $nameEn,
            'slug'        => $slug,
            'description' => $descr,
        ];
        // Gorsel yalnizca yeni dosya yuklendiyse degisir
        if ($image) $alanlar['image'] = $image;
        if ($konumDegisti) {
            $alanlar['parent_id']  = $parentId;
            $alanlar['sort_order'] = dbSiraSonu('categories', ['parent_id' => $parentId]);
        }

        dbTransaction(function () use ($alanlar, $id, $konumDegisti, $eskiUst, $parentId) {
            dbGuncelle('categories', $alanlar, ['id' => (int)$id]);
            if ($konumDegisti) {
                catSiraYenile($eskiUst);
                catSiraYenile($parentId);
            }
        });
        adminRedirect('/admin/categories', 'updated');
    }

    // ---- YENİ EKLE ----
    if ($parentId !== null && !$ustGecerli($parentId)) catBlock('notfound');

    // id AUTO_INCREMENT'ten geliyor; listenin sonuna ekleniyor
    dbEkle('categories', [
        'name'        => $name,
        'name_en'     => $nameEn,
        'slug'        => $slug,
        'image'       => $image,
        'description' => $descr,
        'parent_id'   => $parentId,
        'sort_order'  => dbSiraSonu('categories', ['parent_id' => $parentId]),
    ]);
    adminRedirect('/admin/categories', 'added');
}

// ------------------------------------------------------------
// GÖRÜNÜM
// ------------------------------------------------------------
$flashN  = (int)($_GET['n'] ?? 0);
$message = adminFlash([
    'added'            => 'Kategori eklendi.',
    'updated'          => 'Kategori güncellendi.',
    'deleted'          => 'Kategori silindi.',
    'moved'            => 'Sıralama güncellendi.',
    'noname'           => '⚠️ Kategori adı boş bırakılamaz.',
    'notfound'         => '⚠️ Kayıt bulunamadı.',
    'method'           => '⚠️ Geçersiz istek. Silme işlemi için listedeki Sil düğmesini kullanın.',
    'self_parent'      => '⚠️ Bir kategori kendi altına taşınamaz.',
    'blocked_products' => '⚠️ Silinemedi: bu kategoriye bağlı ' . $flashN . ' ürün var. Önce ürünleri başka bir kategoriye taşıyın ya da silin.',
    'blocked_subs'     => '⚠️ Silinemedi: bu kategorinin ' . $flashN . ' alt kategorisi var. Önce alt kategorileri silin.',
    'parent_has_subs'  => '⚠️ Alt kategorisi olan bir kategori başka kategorinin altına taşınamaz. Önce ' . $flashN . ' alt kategoriyi taşıyın ya da silin.',
]);
$alertClass = (strpos($message, '⚠️') !== false) ? 'alert-danger' : 'alert-success';

$action       = 'list';
$editCat      = null;
$editParentId = null;
$editIsSub    = false;

if (strpos($adminUri, '/categories/add') !== false) {
    $action = 'form';
} elseif (preg_match('#/categories/edit/(\d+)$#', $adminUri, $m)) {
    $action = 'form';
    $editId = (int)$m[1];
    foreach ($categories as $cat) {
        if ($cat['id'] == $editId) { $editCat = $cat; break; }
        foreach ($cat['subcategories'] ?? [] as $sub) {
            if ($sub['id'] == $editId) {
                $editCat      = $sub;
                $editParentId = (int)$cat['id'];
                $editIsSub    = true;
                break 2;
            }
        }
    }
}

adminHeader('Kategoriler');

if ($action === 'form'):
?>

<div class="admin-topbar">
  <h1><?= $editCat ? 'Kategori Düzenle' : 'Yeni Kategori' ?></h1>
  <a href="/admin/categories" class="btn-admin btn-admin-info">&larr; Geri</a>
</div>

<?php if ($message): ?>
<div class="alert <?= $alertClass ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="admin-card">
  <form method="POST" enctype="multipart/form-data">
    <?= csrfField() ?>
    <?php if ($editCat): ?>
    <input type="hidden" name="id" value="<?= (int)$editCat['id'] ?>">
    <?php endif; ?>

    <div class="form-row">
      <div class="form-group">
        <label>Kategori Adı *</label>
        <input type="text" name="name" class="form-control" value="<?= e($editCat['name'] ?? '') ?>" required>
      </div>
      <div class="form-group">
        <label>Category Name (EN)</label>
        <input type="text" name="name_en" class="form-control" value="<?= e($editCat['name_en'] ?? '') ?>" placeholder="İngilizce kategori adı">
      </div>
    </div>

    <div class="form-group">
      <label>Üst Kategori</label>
      <select name="parent_id" class="form-control">
        <option value=""><?= $editCat ? 'Ana Kategori (üst kategori yok)' : 'Ana Kategori Olarak Ekle' ?></option>
        <?php foreach ($categories as $cat): ?>
          <?php if ($editCat && $cat['id'] == $editCat['id']) continue; ?>
        <option value="<?= (int)$cat['id'] ?>" <?= $editParentId === (int)$cat['id'] ? 'selected' : '' ?>>
          <?= e($cat['name']) ?>
        </option>
        <?php endforeach; ?>
      </select>
      <small style="color:#777;">
        <?= $editCat
            ? 'Değiştirirseniz kayıt seçtiğiniz kategorinin altına taşınır. Ürün bağlantıları korunur.'
            : 'Bir kategori seçerseniz alt kategori olarak eklenir.' ?>
      </small>
    </div>

    <div class="form-group">
      <label>URL Adresi (slug)</label>
      <input type="text" name="slug" class="form-control" value="<?= e($editCat['slug'] ?? '') ?>" placeholder="Boş bırakırsanız kategori adından üretilir">
      <small style="color:#777;">
        Adres: /kategori/<strong><?= e($editCat['slug'] ?? '...') ?></strong>
        <?php if ($editCat): ?>
          &nbsp;&mdash;&nbsp; Değiştirirseniz eski adres çalışmaz, arama motorlarındaki bağlantı kırılır.
        <?php endif; ?>
      </small>
    </div>

    <div class="form-group">
      <label>Açıklama</label>
      <textarea name="description" class="form-control"><?= e($editCat['description'] ?? '') ?></textarea>
    </div>

    <div class="form-group">
      <label>Kategori Görseli</label>
      <div class="file-input-wrapper" onclick="this.querySelector('input').click()">
        <input type="file" name="image" accept="image/*">
        <p>Görsel yüklemek için tıklayın</p>
      </div>
      <?php if (!empty($editCat['image'])): ?>
      <div class="image-preview">
        <div class="image-preview-item"><img src="/<?= e($editCat['image']) ?>" alt=""></div>
      </div>
      <?php endif; ?>
    </div>

    <button type="submit" class="btn-admin btn-admin-success">
      <?= $editCat ? 'Güncelle' : 'Kategori Ekle' ?>
    </button>
  </form>
</div>

<?php else: ?>

<div class="admin-topbar">
  <h1>Kategoriler</h1>
  <a href="/admin/categories/add" class="btn-admin btn-admin-primary">+ Yeni Kategori</a>
</div>

<?php if ($message): ?>
<div class="alert <?= $alertClass ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="admin-card">
  <table class="admin-table cat-table">
    <thead>
      <tr>
        <th style="width:60px;">Görsel</th>
        <th>Kategori Adı</th>
        <th>Alt Kategoriler</th>
        <th style="width:70px;">Ürün</th>
        <th style="width:210px;">İşlem</th>
      </tr>
    </thead>
    <tbody>
      <?php $catTotal = count($categories); ?>
      <?php foreach ($categories as $ci => $cat): ?>
      <?php
        $subs      = $cat['subcategories'] ?? [];
        $subTotal  = count($subs);
        $prodCount = catProductCount($cat, $allProducts);
        $canDelete = ($subTotal === 0 && $prodCount === 0);
      ?>
      <tr>
        <td>
          <?php if (!empty($cat['image'])): ?>
          <img src="/<?= e($cat['image']) ?>" alt="" style="width:46px;height:46px;object-fit:cover;border-radius:6px;">
          <?php endif; ?>
        </td>
        <td>
          <strong><?= e($cat['name']) ?></strong>
          <div class="cat-slug">/kategori/<?= e($cat['slug']) ?></div>
        </td>
        <td>
          <?php if ($subTotal): ?>
            <div class="subcat-wrap">
            <?php foreach ($subs as $si => $sub): ?>
              <?php $subCount = catSubProductCount($sub['id'], $allProducts); ?>
              <span class="subcat-chip">
                <span class="subcat-name"><?= e($sub['name']) ?></span>
                <span class="subcat-count" title="Ürün sayısı"><?= $subCount ?></span>
                <a href="/admin/categories/edit/<?= (int)$sub['id'] ?>" title="Düzenle">&#9998;</a>
                <?php if ($si > 0): ?>
                <button type="submit" form="admin-action-form" formaction="/admin/categories/move/<?= (int)$sub['id'] ?>/up" title="Yukarı taşı">&#9650;</button>
                <?php endif; ?>
                <?php if ($si < $subTotal - 1): ?>
                <button type="submit" form="admin-action-form" formaction="/admin/categories/move/<?= (int)$sub['id'] ?>/down" title="Aşağı taşı">&#9660;</button>
                <?php endif; ?>
                <?php if ($subCount === 0): ?>
                <button type="submit" form="admin-action-form" formaction="/admin/categories/delete/<?= (int)$sub['id'] ?>"
                        class="chip-del" title="Sil"
                        onclick="return confirm('Bu alt kategori silinecek. Emin misiniz?')">&times;</button>
                <?php else: ?>
                <span class="chip-lock" title="Bu alt kategoride <?= $subCount ?> ürün var, silinemez">&#128274;</span>
                <?php endif; ?>
              </span>
            <?php endforeach; ?>
            </div>
          <?php else: ?>
            <span style="color:#999;">&mdash;</span>
          <?php endif; ?>
        </td>
        <td><?= $prodCount ?></td>
        <td class="cat-actions">
          <a href="/admin/categories/edit/<?= (int)$cat['id'] ?>" class="btn-admin btn-admin-info btn-admin-sm">Düzenle</a>
          <?php if ($ci > 0): ?>
          <button type="submit" form="admin-action-form" formaction="/admin/categories/move/<?= (int)$cat['id'] ?>/up" class="btn-admin btn-admin-sm btn-move" title="Yukarı taşı">&#9650;</button>
          <?php endif; ?>
          <?php if ($ci < $catTotal - 1): ?>
          <button type="submit" form="admin-action-form" formaction="/admin/categories/move/<?= (int)$cat['id'] ?>/down" class="btn-admin btn-admin-sm btn-move" title="Aşağı taşı">&#9660;</button>
          <?php endif; ?>
          <?php if ($canDelete): ?>
          <button type="submit" form="admin-action-form" formaction="/admin/categories/delete/<?= (int)$cat['id'] ?>"
                  class="btn-admin btn-admin-danger btn-admin-sm"
                  onclick="return confirm('Bu kategori silinecek. Emin misiniz?')">Sil</button>
          <?php else: ?>
          <button type="button" class="btn-admin btn-admin-sm btn-disabled" disabled
                  title="<?= $subTotal ? $subTotal . ' alt kategorisi var' : $prodCount . ' ürünü var' ?>, silinemez">Sil</button>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<p style="color:#777; font-size:13px; margin-top:12px;">
  Bir kategori yalnızca içi boşsa silinebilir. Ürünü ya da alt kategorisi olan kayıtlarda
  Sil düğmesi kapalıdır; önce ürünleri başka bir kategoriye taşıyın.
</p>

<?php endif; ?>

<form id="admin-action-form" method="POST" hidden><?= csrfField() ?></form>
<?php adminFooter(); ?>
