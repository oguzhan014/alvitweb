<?php
/**
 * Veritabanı bağlantı ayarları - ÖRNEK DOSYA
 *
 * Bu dosyayı "config.db.php" adıyla kopyalayın ve kendi
 * bilgilerinizi yazın. config.db.php git'e GÖNDERİLMEZ;
 * her makinede (lokal / canlı) kendi değerleriyle durur.
 *
 *   cp config.db.example.php config.db.php
 *
 * Neden .env değil: Projede composer/vendor yok. .env okumak için
 * elle parser yazmak gerekir. Bu dosya PHP olduğu için web'den
 * istense bile çalıştırılır, içeriği sızmaz.
 */

return [
    // XAMPP varsayılanı: root / şifresiz
    'host'    => '127.0.0.1',
    'port'    => 3306,
    'dbname'  => 'alvit',
    'user'    => 'root',
    'pass'    => '',

    // Değiştirmeyin: Türkçe karakterlerin bozulmaması buna bağlı
    'charset' => 'utf8mb4',
];
