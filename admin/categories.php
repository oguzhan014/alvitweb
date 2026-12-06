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

/** Kullanımdaki tüm kategori ve alt kategori id'leri. */
function catUsedIds($categories) {
    $used = [];
    foreach ($categories as $c) {
        $used[(int)$c['id']] = true;
        foreach ($c['subcategories'] ?? [] as $s) $used[(int)$s['id']] = true;
    }
    return $used;
}

/** Yeni ana kategori id'si. Alt kategori id'leriyle çakışmayacak şekilde seçilir. */
function catNextMainId($categories) {
    $used = catUsedIds($categories);
    $max  = 0;
    foreach ($categories as $c) {
        if ($c['id'] > $max) $max = (int)$c['id'];
    }
    $id = $max + 1;
    while (isset($used[$id])) $id++;
    return $id;
}

/**
 * Yeni alt kategori id'si.
 *
 * Eski "100 * ana_id + mevcut adet + 1" formülü, araya bir silme girdiğinde
 * var olan bir id'yi yeniden üretiyordu. Bunun yerine o kategorinin en büyük
 * alt id'sinden devam edilir ve tüm id'lere karşı çakışma kontrolü yapılır.
 */
function catNextSubId($cat, $categories) {
    $used = catUsedIds($categories);
    $id   = 100 * (int)$cat['id'];
    foreach ($cat['subcategories'] ?? [] as $s) {
        if ($s['id'] > $id) $id = (int)$s['id'];
    }
    $id++;
    while (isset($used[$id])) $id++;
    return $id;
}

/** Aynı slug başka bir kayıtta varsa sonuna -2, -3 ... ekler. */
function catUniqueSlug($slug, $categories, $selfId = null) {
    $taken = [];
    foreach ($categories as $c) {
        if ($selfId === null || $c['id'] != $selfId) $taken[$c['slug']] = true;
        foreach ($c['subcategories'] ?? [] as $s) {
            if ($selfId === null || $s['id'] != $selfId) $taken[$s['slug']] = true;
        }
    }
    if (!isset($taken[$slug])) return $slug;
    $i = 2;
    while (isset($taken[$slug . '-' . $i])) $i++;
    return $slug . '-' . $i;
}

/** İşlem engellendiğinde uyarı koduyla listeye döner. */
function catBlock($code, $n = 0) {
    header('Location: /admin/categories?msg=' . urlencode($code) . '&n=' . (int)$n);
    exit;
}

/** order alanlarını dizideki fiziksel sırayla eşitler. */
function catResequence(&$categories) {
    $i = 1;
    foreach ($categories as &$c) { $c['order'] = $i++; }
    unset($c);
}

// ------------------------------------------------------------
// SİL  (yalnızca POST; CSRF kontrolü admin/index.php'de yapılır)
// İçinde ürün ya da alt kategori varsa silme engellenir.
// ------------------------------------------------------------
if (preg_match('#/categories/delete/(\d+)$#', $adminUri, $m)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') catBlock('method');
    $delId = (int)$m[1];
    $found = false;

    // Ana kategori mi?
    foreach ($categories as $i => $cat) {
        if ($cat['id'] != $delId) continue;
        $found = true;
        if (!empty($cat['subcategories'])) catBlock('blocked_subs', count($cat['subcategories']));
        $n = catProductCount($cat, $allProducts);
        if ($n > 0) catBlock('blocked_products', $n);
        array_splice($categories, $i, 1);
        break;
    }

    // Alt kategori mi?
    if (!$found) {
        foreach ($categories as $ci => $cat) {
            foreach ($cat['subcategories'] ?? [] as $si => $sub) {
                if ($sub['id'] != $delId) continue;
                $found = true;
                $n = catSubProductCount($delId, $allProducts);
                if ($n > 0) catBlock('blocked_products', $n);
                array_splice($categories[$ci]['subcategories'], $si, 1);
                break 2;
            }
        }
    }

    if (!$found) catBlock('notfound');

    catResequence($categories);
    adminSaveJson('categories.json', $categories);
    adminRedirect('/admin/categories', 'deleted');
}

// ------------------------------------------------------------
// SIRALA  (yukarı / aşağı) - dizideki fiziksel sırayı değiştirir
// ------------------------------------------------------------
if (preg_match('#/categories/move/(\d+)/(up|down)$#', $adminUri, $m)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') catBlock('method');
    $moveId = (int)$m[1];
    $step   = $m[2] === 'up' ? -1 : 1;
    $found  = false;

    foreach ($categories as $i => $cat) {
        if ($cat['id'] != $moveId) continue;
        $found = true;
        $j = $i + $step;
        if ($j >= 0 && $j < count($categories)) {
            $tmp = $categories[$i];
            $categories[$i] = $categories[$j];
            $categories[$j] = $tmp;
        }
        break;
    }

    if (!$found) {
        foreach ($categories as $ci => $cat) {
            $subs = $cat['subcategories'] ?? [];
            foreach ($subs as $si => $sub) {
                if ($sub['id'] != $moveId) continue;
                $found = true;
                $sj = $si + $step;
                if ($sj >= 0 && $sj < count($subs)) {
                    $tmp = $categories[$ci]['subcategories'][$si];
                    $categories[$ci]['subcategories'][$si] = $categories[$ci]['subcategories'][$sj];
                    $categories[$ci]['subcategories'][$sj] = $tmp;
                }
                break 2;
            }
        }
    }

    if (!$found) catBlock('notfound');

    catResequence($categories);
    adminSaveJson('categories.json', $categories);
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
    $slug = catUniqueSlug($slug, $categories, $id);

    // Görsel yükleme
    $image = '';
    if (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $uploaded = uploadImage($_FILES['image'], 'categories');
        if ($uploaded) $image = 'assets/images/categories/' . $uploaded;
    }

    if ($id) {
        // ---- GÜNCELLE ----
        $current = null; $curMain = null; $curSub = null; $isSub = false;
        foreach ($categories as $i => $cat) {
            if ($cat['id'] == $id) { $current = $cat; $curMain = $i; break; }
            foreach ($cat['subcategories'] ?? [] as $j => $sub) {
                if ($sub['id'] == $id) {
                    $current = $sub; $curMain = $i; $curSub = $j; $isSub = true;
                    break 2;
                }
            }
        }
        if ($current === null) catBlock('notfound');

        $current['name']        = $name;
        $current['name_en']     = $nameEn;
        $current['slug']        = $slug;
        $current['description'] = $descr;
        if ($image) $current['image'] = $image;

        $currentParentId = $isSub ? (int)$categories[$curMain]['id'] : null;

        if ($parentId === $currentParentId) {
            // Konum değişmedi, yerinde güncelle
            if ($isSub) $categories[$curMain]['subcategories'][$curSub] = $current;
            else        $categories[$curMain] = $current;
        } else {
            // Başka bir üst kategoriye taşı ya da ana kategoriye terfi ettir
            if ($parentId === $id) catBlock('self_parent');
            if (!$isSub && !empty($current['subcategories'])) {
                catBlock('parent_has_subs', count($current['subcategories']));
            }

            if ($isSub) array_splice($categories[$curMain]['subcategories'], $curSub, 1);
            else        array_splice($categories, $curMain, 1);

            if ($parentId) {
                unset($current['subcategories'], $current['order']);
                $placed = false;
                foreach ($categories as $k => $cat) {
                    if ($cat['id'] != $parentId) continue;
                    if (empty($categories[$k]['subcategories'])) $categories[$k]['subcategories'] = [];
                    $categories[$k]['subcategories'][] = $current;
                    $placed = true;
                    break;
                }
                if (!$placed) catBlock('notfound');
            } else {
                if (!isset($current['subcategories'])) $current['subcategories'] = [];
                $categories[] = $current;
            }
        }

        catResequence($categories);
        adminSaveJson('categories.json', $categories);
        adminRedirect('/admin/categories', 'updated');
    }

    // ---- YENİ EKLE ----
    if ($parentId) {
        $placed = false;
        foreach ($categories as $k => $cat) {
            if ($cat['id'] != $parentId) continue;
            if (empty($categories[$k]['subcategories'])) $categories[$k]['subcategories'] = [];
            $categories[$k]['subcategories'][] = [
                'id'          => catNextSubId($categories[$k], $categories),
                'name'        => $name,
                'name_en'     => $nameEn,
                'slug'        => $slug,
                'image'       => $image,
                'description' => $descr,
            ];
            $placed = true;
            break;
        }
        if (!$placed) catBlock('notfound');
    } else {
        $categories[] = [
            'id'            => catNextMainId($categories),
            'name'          => $name,
            'name_en'       => $nameEn,
            'slug'          => $slug,
            'image'         => $image,
            'description'   => $descr,
            'order'         => count($categories) + 1,
            'subcategories' => [],
        ];
    }

    catResequence($categories);
    adminSaveJson('categories.json', $categories);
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
