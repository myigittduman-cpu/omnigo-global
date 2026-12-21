# Fiesta Amazon düzeltme kayıtları

Yetkili ekip, mevcut bulguları ve kanıtları erişimi sınırlı kayıt sisteminde tutar. JSON listesini depo dışında saklayın. Kişisel veri, kimlik bilgisi, bulgu içeriği veya bağlantı eklemeyin. Kimliklerde 2–64 karakter, küçük Latin harfleri, rakam, alt çizgi veya kısa çizgi kullanın. Aşağıdaki kayıt kurgusaldır.

```json
{
  "scope": "fiesta-amazon",
  "findings": [{
    "id": "case-1", "source": "src-1", "owner": "op-1",
    "opened": "2026-01-01", "due": "2026-01-04", "status": "closed",
    "fix": {"author": "dev-2", "day": "2026-01-02", "evidence": "fix-1"},
    "retest": {"reviewer": "qa-3", "day": "2026-01-03", "result": "pass", "fix": "fix-1", "evidence": "test-1"}
  }]
}
```

1. Her mevcut bulguya benzersiz kimlik, kaynak, sorumlu, açılış günü ve onaylı son tarih atayın. Durumu `open` olarak girin.
2. Düzeltme uygulandığında `fix` bölümüne uygulayanı, tarihi ve değişiklik kanıtının kimliğini girin. Durumu `fixed` yapın.
3. Sorumlu ve uygulayandan farklı bir kişi son değişikliği doğrulasın. Başarısızsa kaydı yeniden açın ve önceki denemeleri kayıt sisteminde koruyun. Başarılıysa `retest.fix` alanını son değişiklik kanıtına bağlayın, doğrulama kaydını ekleyin ve `closed` seçin.
4. Her incelemede ve yayın öncesinde `node tools/audit/fiesta-remediation.mjs "DOSYA_YOLU"` çalıştırın. UTC gününe göre geciken kayıtları `late` sütunundan izleyin. Çıkış kodu 1 geçersiz dosyayı, 2 kapanmamış kayıtları, 0 tüm kayıtların biçimsel olarak kapandığını gösterir.

Aracı çalıştıran kişi kaynak envanteri ile listeyi karşılaştırmalı, kanıtların gerçekliğini ve kişilerin bağımsızlığını ayrıca kontrol etmelidir. Araç tek başına yayını durdurmaz.
