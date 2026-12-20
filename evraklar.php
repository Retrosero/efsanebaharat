<?php
// evraklar.php - Tüm işlem fişleri (satış, alış, iade, tahsilat, tediye) tek listede
require_once 'includes/db.php';
include 'includes/header.php';

// e() normalde includes/guvenlik.php'den gelir; o dosyanın bulunmadığı eski kurulumda da sayfa çalışsın
if (!function_exists('e')) {
    function e($deger)
    {
        return htmlspecialchars((string)$deger, ENT_QUOTES, 'UTF-8');
    }
}

const EVRAK_TURLERI = [
    'satis'    => ['ad' => 'Satış',    'renk' => 'bg-green-100 text-green-800'],
    'alis'     => ['ad' => 'Alış',     'renk' => 'bg-blue-100 text-blue-800'],
    'iade'     => ['ad' => 'İade',     'renk' => 'bg-orange-100 text-orange-800'],
    'tahsilat' => ['ad' => 'Tahsilat', 'renk' => 'bg-teal-100 text-teal-800'],
    'tediye'   => ['ad' => 'Tediye',   'renk' => 'bg-red-100 text-red-800'],
    'odeme'    => ['ad' => 'Ödeme',    'renk' => 'bg-red-100 text-red-800'],
];
const EVRAK_ODEME_TURLERI = ['nakit' => 'Nakit', 'kredi_karti' => 'Kredi Kartı', 'kredi' => 'Kredi Kartı', 'havale' => 'Havale/EFT', 'eft' => 'Havale/EFT', 'cek' => 'Çek', 'senet' => 'Senet', 'diger' => 'Diğer'];
const EVRAK_ONAY = ['bekliyor' => 'Bekliyor', 'onaylandi' => 'Onaylandı', 'reddedildi' => 'Reddedildi'];
const EVRAK_PARA = ['TRY' => '₺', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'];

/** GET'ten gelen YYYY-AA-GG tarihini doğrular; geçersizse boş döner. */
function evrakTarihi($deger)
{
    $tarih = is_string($deger) ? DateTime::createFromFormat('!Y-m-d', $deger) : false;
    return $tarih && $tarih->format('Y-m-d') === $deger ? $deger : '';
}

function evrakPara($tutar, $paraBirimi = 'TRY')
{
    return number_format((float)$tutar, 2, ',', '.') . ' ' . (EVRAK_PARA[$paraBirimi] ?? $paraBirimi);
}

function evrakMiktar($miktar)
{
    return rtrim(rtrim(number_format((float)$miktar, 3, ',', '.'), '0'), ',');
}

$baslangic = evrakTarihi($_GET['baslangic'] ?? '');
$bitis = evrakTarihi($_GET['bitis'] ?? '');
if ($baslangic !== '' && $bitis !== '' && $baslangic > $bitis) {
    [$baslangic, $bitis] = [$bitis, $baslangic];
}

$kosullar = [];
$parametreler = [];
if ($baslangic !== '') {
    $kosullar[] = 'e.tarih >= :baslangic';
    $parametreler[':baslangic'] = $baslangic;
}
if ($bitis !== '') {
    $kosullar[] = 'e.tarih <= :bitis';
    $parametreler[':bitis'] = $bitis;
}
$where = $kosullar ? 'WHERE ' . implode(' AND ', $kosullar) : '';

// İade: uygulamanın genelinde (bkz. musteri_detay.php) iptal = 1 olan satış faturasıdır
$evrakSql = "(
    SELECT 'fatura' AS kaynak, f.id, IF(f.fatura_turu = 'satis' AND f.iptal = 1, 'iade', f.fatura_turu) AS tur,
           f.fatura_tarihi AS tarih, f.created_at, f.fatura_no AS evrak_no, f.musteri_id, f.tedarikci_id, f.kullanici_id,
           f.genel_toplam AS tutar, f.toplam_tutar AS ara_toplam, f.indirim_tutari AS iskonto, f.para_birimi, f.aciklama, f.onay_durumu, f.iptal,
           NULL AS odeme_turu, NULL AS odeme_yontemi
    FROM faturalar f
    UNION ALL
    SELECT 'odeme', o.id, o.islem_turu,
           o.islem_tarihi, o.created_at, o.evrak_no, o.musteri_id, o.tedarikci_id, o.kullanici_id,
           o.tutar, o.tutar, 0, 'TRY', o.aciklama, o.onay_durumu, 0,
           o.odeme_turu, o.odeme_yontemi
    FROM odeme_tahsilat o
) e";

$sayfaBoyutu = 50;
$evraklar = [];
$kalemler = [];
$odemeDetaylari = [];
$toplamKayit = 0;
$toplamSayfa = 1;
$sayfaNo = 1;
$hata = false;

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM $evrakSql $where");
    $stmt->execute($parametreler);
    $toplamKayit = (int)$stmt->fetchColumn();
    $toplamSayfa = max(1, (int)ceil($toplamKayit / $sayfaBoyutu));
    $sayfaNo = min($toplamSayfa, max(1, (int)($_GET['sayfa'] ?? 1)));
    $atla = ($sayfaNo - 1) * $sayfaBoyutu;

    $stmt = $pdo->prepare("
        SELECT e.*, k.kullanici_adi,
               COALESCE(NULLIF(TRIM(CONCAT(COALESCE(m.ad, ''), ' ', COALESCE(m.soyad, ''))), ''), t.firma_adi) AS cari_adi
        FROM $evrakSql
        LEFT JOIN musteriler m ON m.id = e.musteri_id
        LEFT JOIN tedarikciler t ON t.id = e.tedarikci_id
        LEFT JOIN kullanicilar k ON k.id = e.kullanici_id
        $where
        ORDER BY e.tarih DESC, e.created_at DESC, e.kaynak, e.id DESC
        LIMIT $sayfaBoyutu OFFSET $atla
    ");
    $stmt->execute($parametreler);
    $evraklar = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Bu sayfadaki evrakların içerikleri tek sorguda alınır
    $idler = ['fatura' => [], 'odeme' => []];
    foreach ($evraklar as $evrak) {
        $idler[$evrak['kaynak']][] = (int)$evrak['id'];
    }
    if ($idler['fatura']) {
        $stmt = $pdo->query("
            SELECT d.fatura_id, COALESCE(NULLIF(d.urun_adi, ''), u.urun_adi, CONCAT('Ürün #', d.urun_id)) AS urun_adi,
                   d.miktar, d.olcum_birimi, d.birim_fiyat,
                   IF(d.toplam_fiyat = 0, d.miktar * d.birim_fiyat, d.toplam_fiyat) AS toplam_fiyat, d.urun_notu
            FROM fatura_detaylari d
            LEFT JOIN urunler u ON u.id = d.urun_id
            WHERE d.fatura_id IN (" . implode(',', $idler['fatura']) . ")
            ORDER BY d.id
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $kalem) {
            $kalemler[$kalem['fatura_id']][] = $kalem;
        }
    }
    if ($idler['odeme']) {
        $stmt = $pdo->query("
            SELECT od.odeme_id, od.cek_senet_no, od.vade_tarihi, b.banka_adi
            FROM odeme_detay od
            LEFT JOIN banka_listesi b ON b.id = od.banka_id
            WHERE od.odeme_id IN (" . implode(',', $idler['odeme']) . ")
            ORDER BY od.id
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $detay) {
            $odemeDetaylari[$detay['odeme_id']] = $detay;
        }
    }
} catch (PDOException $ex) {
    error_log('Evraklar listesi hatası: ' . $ex->getMessage());
    $hata = true;
    $evraklar = [];
}

// Ayrıntı sayfası bağlantısı yalnızca kullanıcının erişebildiği sayfalar için gösterilir
$detaySayfalari = [
    'satis' => 'fatura_detay.php', 'alis' => 'fatura_detay.php', 'iade' => 'fatura_detay.php',
    'tahsilat' => 'tahsilat_detay.php', 'tediye' => 'tediye_makbuz.php',
];
$erisim = [];
foreach (array_unique($detaySayfalari) as $detaySayfasi) {
    $erisim[$detaySayfasi] = sayfaErisimKontrol($pdo, $detaySayfasi);
}

$sayfaAdresi = fn($no) => 'evraklar.php?' . http_build_query(array_filter(['baslangic' => $baslangic, 'bitis' => $bitis]) + ['sayfa' => $no]);
?>

<div class="p-4">
  <h1 class="text-xl font-semibold mb-4">Evraklar</h1>

  <form method="get" action="evraklar.php" class="bg-white rounded-lg shadow-sm p-4 mb-4 flex flex-wrap items-end gap-3">
    <div>
      <label for="baslangic" class="block text-sm text-gray-600 mb-1">Başlangıç tarihi</label>
      <input type="date" id="baslangic" name="baslangic" value="<?= e($baslangic) ?>" class="border border-gray-300 rounded px-3 py-2 text-sm">
    </div>
    <div>
      <label for="bitis" class="block text-sm text-gray-600 mb-1">Bitiş tarihi</label>
      <input type="date" id="bitis" name="bitis" value="<?= e($bitis) ?>" class="border border-gray-300 rounded px-3 py-2 text-sm">
    </div>
    <button type="submit" class="bg-primary text-white rounded px-4 py-2 text-sm font-medium">Filtrele</button>
    <?php if ($baslangic !== '' || $bitis !== ''): ?>
      <a href="evraklar.php" class="px-3 py-2 text-sm text-gray-600 hover:underline">Temizle</a>
    <?php endif; ?>
    <span class="text-sm text-gray-500 md:ml-auto py-2"><?= number_format($toplamKayit, 0, ',', '.') ?> evrak</span>
  </form>

  <?php if ($hata): ?>
    <div class="p-4 rounded bg-red-50 text-red-700 text-sm">Evraklar yüklenemedi. Lütfen sayfayı yenileyin.</div>
  <?php else: ?>
  <div class="bg-white rounded-lg shadow-sm overflow-x-auto">
    <table class="min-w-full text-sm" id="evrakTablosu">
      <thead class="bg-gray-50 text-gray-600">
        <tr>
          <th scope="col" class="w-10 p-3"><span class="sr-only">İçerik</span></th>
          <th scope="col" class="text-left p-2 md:p-3 font-medium">Tarih</th>
          <th scope="col" class="text-left p-3 font-medium hidden md:table-cell">Tür</th>
          <th scope="col" class="text-left p-3 font-medium hidden md:table-cell">Evrak No</th>
          <th scope="col" class="text-left p-2 md:p-3 font-medium">Cari</th>
          <th scope="col" class="text-right p-2 md:p-3 font-medium">Tutar</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$evraklar): ?>
          <tr><td colspan="6" class="p-6 text-center text-gray-500"><?= $kosullar ? 'Bu tarih aralığında evrak yok.' : 'Henüz evrak yok.' ?></td></tr>
        <?php endif; ?>
        <?php foreach ($evraklar as $evrak):
            $tur = EVRAK_TURLERI[$evrak['tur']] ?? ['ad' => $evrak['tur'], 'renk' => 'bg-gray-100 text-gray-800'];
            $satirId = 'icerik-' . $evrak['kaynak'] . '-' . (int)$evrak['id'];
            $evrakNo = $evrak['evrak_no'] ?: '#' . str_pad($evrak['id'], 8, '0', STR_PAD_LEFT);
            $detaySayfasi = $detaySayfalari[$evrak['tur']] ?? null;
        ?>
          <tr class="evrak-satiri border-t cursor-pointer hover:bg-gray-50">
            <td class="p-1 md:p-3 text-center">
              <button type="button" aria-expanded="false" aria-controls="<?= $satirId ?>" aria-label="<?= e($tur['ad'] . ' ' . $evrakNo) ?> içeriği" class="w-7 h-7 rounded hover:bg-gray-200">
                <i class="ri-arrow-down-s-line text-lg"></i>
              </button>
            </td>
            <td class="p-2 md:p-3 whitespace-nowrap"><?= date('d.m.Y', strtotime($evrak['tarih'])) ?></td>
            <td class="p-3 whitespace-nowrap hidden md:table-cell"><span class="px-2 py-1 rounded-full text-xs font-medium <?= $tur['renk'] ?>"><?= e($tur['ad']) ?></span></td>
            <td class="p-3 whitespace-nowrap hidden md:table-cell"><?= e($evrakNo) ?></td>
            <td class="p-2 md:p-3 [overflow-wrap:anywhere]">
              <?= e($evrak['cari_adi'] ?: '-') ?>
              <div class="md:hidden mt-1"><span class="px-2 py-0.5 rounded-full text-xs font-medium <?= $tur['renk'] ?>"><?= e($tur['ad']) ?></span></div>
            </td>
            <td class="p-2 md:p-3 text-right whitespace-nowrap font-medium"><?= evrakPara($evrak['tutar'], $evrak['para_birimi']) ?></td>
          </tr>
          <tr id="<?= $satirId ?>" class="bg-gray-50" hidden>
            <td colspan="6" class="px-2 md:px-12 py-4">
              <?php if ($evrak['kaynak'] === 'fatura'): ?>
                <?php if (!empty($kalemler[$evrak['id']])): ?>
                  <div class="overflow-x-auto bg-white border rounded">
                    <table class="min-w-full text-sm">
                      <thead class="text-gray-600 border-b">
                        <tr>
                          <th scope="col" class="text-left p-2 font-medium">Ürün</th>
                          <th scope="col" class="text-right p-2 font-medium">Miktar</th>
                          <th scope="col" class="text-right p-2 font-medium hidden md:table-cell">Birim Fiyat</th>
                          <th scope="col" class="text-right p-2 font-medium">Tutar</th>
                        </tr>
                      </thead>
                      <tbody>
                        <?php foreach ($kalemler[$evrak['id']] as $kalem): ?>
                          <tr class="border-b last:border-0">
                            <td class="p-2"><?= e($kalem['urun_adi']) ?><?php if (!empty($kalem['urun_notu'])): ?><div class="text-xs text-gray-500"><?= e($kalem['urun_notu']) ?></div><?php endif; ?></td>
                            <td class="p-2 text-right whitespace-nowrap"><?= evrakMiktar($kalem['miktar']) ?> <?= e($kalem['olcum_birimi']) ?><div class="md:hidden text-xs text-gray-500">× <?= evrakPara($kalem['birim_fiyat'], $evrak['para_birimi']) ?></div></td>
                            <td class="p-2 text-right whitespace-nowrap hidden md:table-cell"><?= evrakPara($kalem['birim_fiyat'], $evrak['para_birimi']) ?></td>
                            <td class="p-2 text-right whitespace-nowrap"><?= evrakPara($kalem['toplam_fiyat'], $evrak['para_birimi']) ?></td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                  <?php
                  $iskonto = (float)$evrak['iskonto'];
                  $tutarli = abs((float)$evrak['ara_toplam'] - $iskonto - (float)$evrak['tutar']) < 0.01;
                  ?>
                  <div class="text-right mt-2 text-gray-600">
                    <?php if ($tutarli && $iskonto > 0): ?>
                      Ara toplam: <?= evrakPara($evrak['ara_toplam'], $evrak['para_birimi']) ?> · İskonto: <?= evrakPara($iskonto, $evrak['para_birimi']) ?> ·
                    <?php elseif (!$tutarli && abs((float)$evrak['ara_toplam'] - (float)$evrak['tutar']) >= 0.01): ?>
                      <?php // Eski sürümde düzenlenen bazı faturalarda genel_toplam güncellenmemiş; fark gizlenmez ?>
                      <div class="text-orange-700">Dikkat: kalemlerin toplamı <?= evrakPara($evrak['ara_toplam'], $evrak['para_birimi']) ?>, kayıtlı fatura toplamından farklı.</div>
                    <?php endif; ?>
                    <span class="font-semibold text-gray-900">Toplam: <?= evrakPara($evrak['tutar'], $evrak['para_birimi']) ?></span>
                  </div>
                <?php else: ?>
                  <p class="text-gray-500">Bu faturada ürün kalemi yok.</p>
                <?php endif; ?>
              <?php endif; ?>

              <dl class="flex flex-wrap gap-x-8 gap-y-2 mt-2">
                <?php
                $bilgiler = ['Evrak no' => $evrakNo];
                if ($evrak['kaynak'] === 'odeme') {
                    // Tahsilat düzenleme ekranı yalnızca odeme_yontemi'ni günceller; varsayılan 'Nakit' ise asıl kayıt odeme_turu'dur
                    $yontem = $evrak['odeme_yontemi'] !== 'Nakit' ? $evrak['odeme_yontemi'] : $evrak['odeme_turu'];
                    $odeme = $odemeDetaylari[$evrak['id']] ?? [];
                    $bilgiler['Ödeme şekli'] = EVRAK_ODEME_TURLERI[$yontem] ?? $yontem;
                    $bilgiler['Banka'] = $odeme['banka_adi'] ?? '';
                    $bilgiler['Çek/Senet no'] = $odeme['cek_senet_no'] ?? '';
                    $bilgiler['Vade'] = !empty($odeme['vade_tarihi']) ? date('d.m.Y', strtotime($odeme['vade_tarihi'])) : '';
                }
                $bilgiler['Açıklama'] = $evrak['aciklama'];
                $bilgiler['Onay'] = EVRAK_ONAY[$evrak['onay_durumu']] ?? $evrak['onay_durumu'];
                $bilgiler['İptal'] = $evrak['iptal'] && $evrak['tur'] !== 'iade' ? 'Evet' : '';
                $bilgiler['Kaydeden'] = $evrak['kullanici_adi'];
                $bilgiler['Kayıt zamanı'] = date('d.m.Y H:i', strtotime($evrak['created_at']));
                foreach ($bilgiler as $etiket => $deger):
                    if ((string)$deger === '') {
                        continue;
                    }
                ?>
                  <div><dt class="text-xs text-gray-500"><?= e($etiket) ?></dt><dd><?= nl2br(e($deger)) ?></dd></div>
                <?php endforeach; ?>
              </dl>

              <?php if ($detaySayfasi && $erisim[$detaySayfasi]): ?>
                <a href="<?= $detaySayfasi ?>?id=<?= (int)$evrak['id'] ?>" class="inline-block mt-3 text-primary hover:underline">Evrakı aç</a>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($toplamSayfa > 1): ?>
    <nav class="flex items-center justify-center gap-4 mt-4 text-sm" aria-label="Sayfalar">
      <?php if ($sayfaNo > 1): ?><a class="px-3 py-2 border rounded bg-white hover:bg-gray-50" href="<?= e($sayfaAdresi($sayfaNo - 1)) ?>">Önceki</a><?php endif; ?>
      <span class="text-gray-600">Sayfa <?= $sayfaNo ?> / <?= $toplamSayfa ?></span>
      <?php if ($sayfaNo < $toplamSayfa): ?><a class="px-3 py-2 border rounded bg-white hover:bg-gray-50" href="<?= e($sayfaAdresi($sayfaNo + 1)) ?>">Sonraki</a><?php endif; ?>
    </nav>
  <?php endif; ?>
  <?php endif; ?>
</div>

<script>
  // Satıra (veya oka) tıklanınca evrakın içeriği hemen altında açılır/kapanır
  document.getElementById('evrakTablosu')?.addEventListener('click', (olay) => {
    const satir = olay.target.closest('.evrak-satiri');
    if (!satir) return;
    const dugme = satir.querySelector('button');
    const icerik = document.getElementById(dugme.getAttribute('aria-controls'));
    icerik.hidden = !icerik.hidden;
    dugme.setAttribute('aria-expanded', String(!icerik.hidden));
    dugme.querySelector('i').className = (icerik.hidden ? 'ri-arrow-down-s-line' : 'ri-arrow-up-s-line') + ' text-lg';
  });
</script>

<?php include 'includes/footer.php'; ?>
