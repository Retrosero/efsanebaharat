<?php
// urun_sil.php
// Fatura satırı ya da stok hareketi olan ürün silinmez, pasife alınır: geçmiş satış kayıtları korunur.
require_once 'includes/db.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id'])) {
    $id = intval($_POST['id']);

    try {
        $stmt = $pdo->prepare("
            SELECT EXISTS(SELECT 1 FROM fatura_detaylari WHERE urun_id = :id1)
                OR EXISTS(SELECT 1 FROM stok_hareketleri WHERE urun_id = :id2)
        ");
        $stmt->execute([':id1' => $id, ':id2' => $id]);

        if ($stmt->fetchColumn()) {
            $pdo->prepare("UPDATE urunler SET aktif = 0 WHERE id = ?")->execute([$id]);
            echo json_encode([
                'success' => true,
                'pasif' => true,
                'mesaj' => 'Ürünün geçmiş satış/stok kayıtları olduğu için silinmedi, pasife alındı. Geçmiş faturalar korunuyor.',
            ]);
        } else {
            $pdo->prepare("DELETE FROM urunler WHERE id = ?")->execute([$id]);
            echo json_encode(['success' => true, 'pasif' => false, 'mesaj' => 'Ürün başarıyla silindi.']);
        }
    } catch (PDOException $e) {
        error_log('urun_sil.php: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Ürün silinemedi.']);
    }
} else {
    echo json_encode(['success' => false, 'error' => 'Geçersiz istek.']);
}
