<?php
/**
 * Cron Görevi: Giden e-Fatura Satış Özeti (WhatsApp)
 *
 * Görev kodu: giden_efatura_ozet_whatsapp
 * Parametreler:
 *   dry      (checkbox) — işaretliyse mesaj göndermez, metni çıktıya basar
 *   grup_jid (text)     — mesajın gideceği WhatsApp grubu (...@g.us)
 *
 * İçerik: Ayın 1'inden bugüne kesilen faturaların satış kanalına (personel /
 *         pazaryeri) göre toplamı, tutara göre azalan sırada.
 *
 * Kural: Durum=1, FaturaNo LIKE 'TLN%'; taslak, iptal ve GİB portalından iptal
 *        edilenler hariç. Tutarlar KDV DAHİL, dövizli faturalar TL karşılığıdır.
 *        Kanal adı giden-efaturalar.php'deki kanalMetni() ile aynı kurala göre belirlenir.
 */

require_once __DIR__ . '/../../admin/includes/EntegrasyonHelper.php';
require_once __DIR__ . '/../../admin/includes/FaturaKur.php';

function gorev_giden_efatura_ozet_whatsapp(array $params, $db): array
{
    $dryRun  = !empty($params['dry']);
    $grupJid = trim((string)($params['grup_jid'] ?? ''));

    if (!preg_match('/^[0-9-]+@g\.us$/', $grupJid)) {
        return [
            'durum' => CRON_DURUM_HATA,
            'sonuc' => 'Geçerli WhatsApp grup kimliği yok — zamanlayıcıdaki grup_jid kontrol edilmeli.',
            'cikti' => '[HATA] grup_jid: ' . ($grupJid !== '' ? $grupJid : '(boş)') . "\n",
        ];
    }

    $satirlar = $db->fetchAll("
        SELECT x.Kanal, COUNT(*) AS Adet, SUM(x.Tutar) AS Toplam
        FROM (
            SELECT
                COALESCE(
                    N'İnternet — ' + pz.pazaryeri_adi,
                    kh.kullanici_ad + ' ' + kh.kullanici_soyad,
                    ko.kullanici_ad + ' ' + ko.kullanici_soyad,
                    N'Satış Yetkilisi'
                ) AS Kanal,
                " . FG_TL_TUTAR . " AS Tutar
            FROM dbo.FaturalarGiden fg
            " . FG_KUR_APPLY . "
            OUTER APPLY (
                SELECT TOP 1 p.Pazaryerleri_Ad AS pazaryeri_adi
                FROM dbo.PazaryeriSiparisleri ps
                INNER JOIN dbo.tanim_Pazaryerleri p ON p.Pazaryerleri_id = ps.Pazaryerleri_id
                WHERE ps.PazaryeriSiparisleri_Fatura_id = fg.FaturalarGiden_id AND ps.Durum = 1
            ) pz
            LEFT JOIN dbo.Teklifler t ON fg.FaturalarGiden_Teklif_id = t.Teklifler_id
            LEFT JOIN dbo.kullanicilar kh ON t.Teklifler_hazirlayan_id = kh.kullanici_id
            LEFT JOIN dbo.kullanicilar ko ON fg.OlusturanKullanici = ko.kullanici_id
            WHERE fg.Durum = 1
              AND fg.FaturalarGiden_FaturaNo LIKE 'TLN%'
              AND ISNULL(fg.FaturalarGiden_Durum, '') NOT IN ('Taslak', 'CANCELLED', 'CANCEL')
              AND ISNULL(fg.FaturalarGiden_GIBDurum, '') NOT IN ('CANCELLED', 'CANCEL')
              AND ISNULL(fg.FaturalarGiden_HariciIptal, 0) = 0
              AND fg.FaturalarGiden_Tarih >= DATEFROMPARTS(YEAR(GETDATE()), MONTH(GETDATE()), 1)
              AND fg.FaturalarGiden_Tarih < DATEADD(DAY, 1, CAST(GETDATE() AS DATE))
        ) x
        GROUP BY x.Kanal
        ORDER BY Toplam DESC
    ");

    // Ayın ilk günü henüz fatura kesilmemişse gruba boş tablo gönderilmez
    if (!$satirlar) {
        return [
            'durum' => CRON_DURUM_BASARILI,
            'sonuc' => 'Bu ay henüz fatura yok — mesaj gönderilmedi.',
            'cikti' => '',
        ];
    }

    $tablo = [];
    foreach ($satirlar as $s) {
        $tablo[] = [trim((string)$s['Kanal']), number_format((float)$s['Toplam'], 0, ',', '.')];
    }

    $adet   = array_sum(array_column($satirlar, 'Adet'));
    $toplam = number_format((float)array_sum(array_column($satirlar, 'Toplam')), 0, ',', '.');
    $genel  = ['Genel Toplam', $toplam];

    // Sütun hizası: str_pad bayt saydığı için Türkçe harflerde kayar, mb_strlen kullanılır
    $adGenislik    = max(array_map(fn($r) => mb_strlen($r[0]), [...$tablo, $genel]));
    $tutarGenislik = max(array_map(fn($r) => mb_strlen($r[1]), [...$tablo, $genel]));

    $satirYaz = fn(array $r): string => $r[0]
        . str_repeat(' ', $adGenislik - mb_strlen($r[0]) + 1)
        . str_repeat(' ', $tutarGenislik - mb_strlen($r[1])) . $r[1];

    $mesaj = "📊 *Aylık Satış Özeti*\n"
        . date('01.m.Y') . ' - ' . date('d.m.Y H:i') . "\n\n"
        . "```" . implode("\n", array_map($satirYaz, $tablo)) . "\n"
        . str_repeat('-', $adGenislik + 1 + $tutarGenislik) . "\n"
        . $satirYaz($genel) . "```\n\n"
        . "_Tutarlar ₺, KDV dahildir._";

    $ozet = "{$adet} fatura / {$toplam} ₺";

    if ($dryRun) {
        return [
            'durum' => CRON_DURUM_BASARILI,
            'sonuc' => 'Deneme modu — mesaj gönderilmedi. ' . $ozet,
            'cikti' => "[DRY-RUN] Alıcı grup olacaktı: {$grupJid}\n\n{$mesaj}\n",
        ];
    }

    $sonuc = (new EntegrasyonHelper($db))->whatsappGonder($grupJid, $mesaj);

    if (!$sonuc['success']) {
        $hata = is_string($sonuc['message']) ? $sonuc['message'] : json_encode($sonuc['message'], JSON_UNESCAPED_UNICODE);

        return [
            'durum' => CRON_DURUM_HATA,
            'sonuc' => 'WhatsApp mesajı gönderilemedi: ' . $hata,
            'cikti' => "[HATA] {$hata}\n",
        ];
    }

    return [
        'durum' => CRON_DURUM_BASARILI,
        'sonuc' => $ozet,
        'cikti' => "[OK] Gönderildi: {$grupJid}\n\n{$mesaj}\n",
    ];
}
