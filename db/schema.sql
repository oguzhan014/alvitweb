-- ============================================================
-- ALVIT - MySQL Şeması (8 tablo)
-- ============================================================
-- Yol haritası: notlar/mysql-gecis-raporu.md, Aşama 2
--
-- Kullanım:
--   mysql -u root < db/schema.sql
--
-- Not: Bu dosya veritabanını SIFIRDAN kurar. Var olan alvit
-- veritabanını düşürmez; önce elle DROP etmek gerekir.
-- ============================================================

CREATE DATABASE IF NOT EXISTS `alvit`
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_unicode_ci;

USE `alvit`;

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 1. settings  (tek satır, id = 1)
-- ------------------------------------------------------------
-- social: iç içe nesne (facebook/instagram/youtube/linkedin).
-- JSON tutuluyor ki getSettings() bugünküyle birebir aynı dizi
-- şeklini döndürsün ve çağıran hiçbir yer değişmesin.
CREATE TABLE `settings` (
  `id`               TINYINT UNSIGNED NOT NULL,
  `site_name`        VARCHAR(190)  NOT NULL DEFAULT '',
  `site_slogan`      VARCHAR(255)  NOT NULL DEFAULT '',
  `site_description` TEXT              NULL,
  `phone`            VARCHAR(50)   NOT NULL DEFAULT '',
  `email`            VARCHAR(190)  NOT NULL DEFAULT '',
  `address`          VARCHAR(500)  NOT NULL DEFAULT '',
  `logo`             VARCHAR(255)  NOT NULL DEFAULT '',
  `logo_footer`      VARCHAR(255)  NOT NULL DEFAULT '',
  `footer_text`      VARCHAR(500)  NOT NULL DEFAULT '',
  `admin_user`       VARCHAR(100)  NOT NULL DEFAULT '',
  `admin_pass`       VARCHAR(255)  NOT NULL DEFAULT '',
  `social`           JSON              NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 2. categories  (ana + alt kategoriler tek tabloda)
-- ------------------------------------------------------------
-- parent_id NULL  -> ana kategori
-- parent_id dolu  -> alt kategori
--
-- Mevcut ID'ler (1-5, 101-110, 401-406) AYNEN korunur; 132 ürün
-- bu sayılara bağlı. AUTO_INCREMENT bu yüzden 407'den başlar.
--
-- sort_order, JSON dizisindeki fiziksel sıradan doldurulur.
-- Alt kategorilerde 'order' alanı hiç yoktu; ana kategorilerde
-- vardı ama hiçbir yerde kullanılmıyordu.
CREATE TABLE `categories` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id`   INT UNSIGNED     NULL,
  `name`        VARCHAR(190) NOT NULL,
  `name_en`     VARCHAR(190) NOT NULL DEFAULT '',
  `slug`        VARCHAR(190) NOT NULL,
  `image`       VARCHAR(255) NOT NULL DEFAULT '',
  `description` TEXT             NULL,
  `sort_order`  INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_slug` (`slug`),
  KEY `ix_categories_parent_sort` (`parent_id`, `sort_order`),
  CONSTRAINT `fk_categories_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=407 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 3. collections
-- ------------------------------------------------------------
-- product_ids ve count TAŞINMIYOR:
--   - product_ids hiçbir yerde okunmuyordu (bkz. rapor 4.4)
--   - count her istekte helpers.php:236'da hesaplanıyor
-- Ürün bağı ters yönden, products.collection_slug ile kuruluyor.
-- Bu sayede collection_products ara tablosuna da gerek kalmıyor.
--
-- sort_order, ürün sayısına göre sıralamada eşitlik bozucu olarak
-- kullanılır (getCollections() sayıya göre azalan sıralıyor).
CREATE TABLE `collections` (
  `slug`       VARCHAR(190) NOT NULL,
  `title`      VARCHAR(255) NOT NULL,
  `title_en`   VARCHAR(255) NOT NULL DEFAULT '',
  `image`      VARCHAR(255) NOT NULL DEFAULT '',
  `source_url` VARCHAR(500)     NULL,
  `sort_order` INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 4. products
-- ------------------------------------------------------------
-- Alt veriler JSON kolonda: ürün başına en fazla 1 görsel ve
-- 1 doküman var, en uzun spec_rows 332 karakter. Ayrı tablolara
-- bölmek bu ölçekte sadece JOIN maliyeti getirir.
--
-- AUTO_INCREMENT 228: en büyük mevcut ID 227 (ürün sayısı 132,
-- aradaki ID'ler silinmiş). Belirtilmezse yeni kayıt eski bir
-- ID'yi geri kullanır ve koleksiyon/ürün bağları karışır.
CREATE TABLE `products` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`            VARCHAR(255) NOT NULL,
  `name_en`         VARCHAR(255) NOT NULL DEFAULT '',
  `slug`            VARCHAR(190) NOT NULL,
  `code`            VARCHAR(100) NOT NULL DEFAULT '',
  `category_id`     INT UNSIGNED NOT NULL,
  `subcategory_id`  INT UNSIGNED     NULL,
  `features`        VARCHAR(500) NOT NULL DEFAULT '',
  `features_en`     VARCHAR(500) NOT NULL DEFAULT '',
  `palet`           VARCHAR(50)  NOT NULL DEFAULT '',
  `featured`        TINYINT(1)   NOT NULL DEFAULT 0,
  `collection_slug` VARCHAR(190)     NULL,
  `source_url`      VARCHAR(500)     NULL,
  `images`          JSON             NULL,
  `documents`       JSON             NULL,
  `highlights`      JSON             NULL,
  `attributes`      JSON             NULL,
  `spec_columns`    JSON             NULL,
  `spec_rows`       JSON             NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_slug` (`slug`),
  KEY `ix_products_category` (`category_id`),
  KEY `ix_products_subcategory` (`subcategory_id`),
  KEY `ix_products_collection` (`collection_slug`),
  KEY `ix_products_code` (`code`),
  KEY `ix_products_featured` (`featured`),
  CONSTRAINT `fk_products_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_products_subcategory`
    FOREIGN KEY (`subcategory_id`) REFERENCES `categories` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_products_collection`
    FOREIGN KEY (`collection_slug`) REFERENCES `collections` (`slug`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=228 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 5. pages  (kurumsal.json buraya katıldı)
-- ------------------------------------------------------------
-- kurumsal.json'un 6 anahtarının tamamı pages slug'larıyla
-- eşleşiyordu ve pages/page.php:20 veriyi slug ile çekiyordu;
-- yani zaten 1:1 bir uzantıydı. Ayrı tablo gereksiz JOIN demek.
--
-- content en uzun 12.379 karakter -> MEDIUMTEXT.
CREATE TABLE `pages` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug`       VARCHAR(190) NOT NULL,
  `title`      VARCHAR(255) NOT NULL,
  `title_en`   VARCHAR(255) NOT NULL DEFAULT '',
  `content`    MEDIUMTEXT       NULL,
  `content_en` MEDIUMTEXT       NULL,
  `type`       VARCHAR(40)  NOT NULL DEFAULT 'text',
  `sort_order` INT          NOT NULL DEFAULT 0,
  `source_url` VARCHAR(500)     NULL,
  `documents`  JSON             NULL,
  `videos`     JSON             NULL,
  -- vizyon-misyon sayfasindaki vizyon/misyon kutulari ve deger kartlari.
  -- pages/page.php bunlari dogrudan basar; serbest sekilli oldugu icin JSON.
  -- NOT: `values` MySQL'de ayrilmis sozcuk, her yerde ters tirnakla yazilmali.
  `blocks`     JSON             NULL,
  `values`     JSON             NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pages_slug` (`slug`),
  KEY `ix_pages_sort` (`sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 6. sliders
-- ------------------------------------------------------------
CREATE TABLE `sliders` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`       VARCHAR(255) NOT NULL DEFAULT '',
  `title_en`    VARCHAR(255) NOT NULL DEFAULT '',
  `subtitle`    VARCHAR(500) NOT NULL DEFAULT '',
  `subtitle_en` VARCHAR(500) NOT NULL DEFAULT '',
  `image`       VARCHAR(255) NOT NULL DEFAULT '',
  `link`        VARCHAR(255) NOT NULL DEFAULT '',
  `active`      TINYINT(1)   NOT NULL DEFAULT 1,
  `sort_order`  INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `ix_sliders_active_sort` (`active`, `sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 7. certificates
-- ------------------------------------------------------------
-- JSON'da 'order' alanı yoktu; sort_order dizi indeksinden gelir.
CREATE TABLE `certificates` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(255) NOT NULL,
  `category`   VARCHAR(190) NOT NULL DEFAULT '',
  `file`       VARCHAR(255) NOT NULL DEFAULT '',
  `sort_order` INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `ix_certificates_category_sort` (`category`, `sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- 8. messages  (iletişim formu - pages/contact.php:28 buraya yazar)
-- ------------------------------------------------------------
CREATE TABLE `messages` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(190) NOT NULL DEFAULT '',
  `email`      VARCHAR(190) NOT NULL DEFAULT '',
  `subject`    VARCHAR(255) NOT NULL DEFAULT '',
  `message`    TEXT             NULL,
  `created_at` DATETIME     NOT NULL,
  `is_read`    TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `ix_messages_read_created` (`is_read`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
