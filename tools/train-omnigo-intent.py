"""Train a small Turkish intent MLP on synthetic queries only. Python 3, numpy."""
import base64
import collections
import json
import os
import pathlib
import re
import textwrap
import zlib

os.environ["OPENBLAS_NUM_THREADS"] = "1"
import numpy as np

SAMPLES = {
    "summary": "günlük özet|günün özeti|işler nasıl|günlük yönetici özeti|mağaza özeti|günlük rapor|genel bakış|durum raporu|genel durum nasıl|neler oldu|işler ne durumda|günümü özetle|bugünkü durum|mağazamın genel durumunu göster|günlük performans",
    "priorities": "önceliklerim neler|hangi işlemler önemli|neye dikkat etmeliyim|ne yapmalıyım|ilgilenmem gereken konular|önemli işler|nereden başlamalıyım|acil işler|önemli işlemler|yapılacaklar listesi|öncelikli sorunları sırala|hangi konuları kontrol edeyim|önerilerin neler|hangi işlemler bekliyor",
    "sales": "satışları göster|kaç adet sattık|satışlar nasıl|cirom ne kadar|toplam ciro|sipariş adedi|kaç sipariş geldi|sipariş sayısı|satış tutarı|ciro analizi|ne kadar sattım|ne kadar satış yaptık|günlük satışlar|toplam satış tutarını getir|pazaryeri satışları|satış özeti|ciromu göster|ciro nedir|sipariş toplamı|satış rakamları",
    "compare": "hangi mağazam daha fazla satış yaptı|mağaza karşılaştırması|en çok satan mağaza|mağazaları karşılaştır|en yüksek cirolu mağaza|hangi müşterimin satışı daha fazla|tüm mağazaların cirosu|satışa göre mağaza sıralaması|hangi mağazam önde|en iyi mağaza|mağazalara göre ciro|mağazalar arası kıyaslama|mağazaların satışlarını kıyasla",
    "profit": "kârlılık analizi|karım ne kadar|kâr marjı|ne kadar kazandık|net kazanç|karlılık nasıl|zarar ediyor muyum|kar zarar durumu|zarar eden ürünler|kârlı ürünler|karlılığı yorumla|ne kadar kar ettik|kazancım|satışlardan elde edilen kar|kar analizi",
    "payouts": "gelecek yedi gün hakediş|hakedişlerimi göster|beklenen ödemeler|ne kadar ödeme alacağım|hesabıma kaç lira yatacak|önümüzdeki 7 gün ne kadar hakedişim var|ödeme takvimi|tahsilat tutarı|yaklaşan tahsilatlar|ne zaman para gelecek|ödeme tarihleri|haftalık hak ediş|bu hafta yatacak para|hak edişlerim|pazaryerinden gelecek ödeme|ödemelerim",
    "anomaly": "satışlar neden düştü|satışlarım neden azaldı|ciro düşüşü|satış anomalileri|olağan dışı satışlar|anormal satış hareketleri|geçen aya göre satışlar nasıl|satışlarda sapma var mı|satış değişimi|satış artışı|ciromdaki düşüşü açıkla|satışları geçen ayla kıyasla|ciro farkı|satış trendi|ciro neden düştü|satış düşen kanallar|siparişlerim azaldı",
    "stock": "stoklarım ne durumda|stok tükenme tahmini|hangi ürünler bitmek üzere|kaç günlük stok kaldı|stok riski|azalan stoklar|stoğu biten ürünleri göster|hangi ürünlerin stoğu tükenmek üzere|kritik stoklar|hangi ürünleri sipariş etmeliyim|stoğum yeterli mi|stok ne zaman biter|stokta kaç tane kaldı|stoğu az kalanlar|stok analizi|tükenecek ürünler",
    "competitors": "rakip fiyatlarını göster|rakip analizi|hangi ürünlerde pahalıyım|rakiplerden daha pahalı olduğumuz ürünler|piyasadan yüksek fiyatlar|en düşük rakip fiyatı|buybox kaybedenler|rakibe göre pahalı ürünler|rekabet durumu|rakiplerden ucuz muyum|ürün fiyatlarını rakiple karşılaştır|en ucuz satıcı|fiyat karşılaştırması|rakipler kaça satıyor",
    "price": "fiyat önerisi|kaça satayım|bu ürünü kaç liraya satmamı önerirsin|kaç TL ye satmalıyım|önerilen satış fiyatı|hangi fiyatla satmalıyım|satış fiyatı öner|ne fiyat vereyim|ne kadara satayım|ürün fiyatını hesapla|fiyat tavsiyesi|ideal fiyat|bu ürün için önerin nedir|fiyat öner|kaça satmalıyım",
    "price_anomaly": "fiyat değişimlerini göster|fiyat anomalisi|anormal fiyat hareketleri|fiyat sapmaları|fiyatı düşen ürünler|ani fiyat artışı|fiyatı değişenler|olağan dışı fiyatlar|fiyat hareketlerini göster|fiyat geçmişinde sapma|rakip fiyat değişimi|fiyatları düşenler|fiyatı aniden yükselenler",
    "health": "hangi pazaryerlerinde aktarım sorunu yaşandı|aktarım hatalarını göster|entegrasyonlar ne durumda|bağlantı kontrolü|aktarımlar çalışıyor mu|hatalı bağlantılar|senkronizasyon durumu|hangi pazaryerinde sorun var|aktarım sağlığı|bağlantı sorunları|pazaryeri hataları|entegrasyon arızaları|aktarım problemi|veri akışı kesildi mi|aktarım gecikmeleri|hakediş aktarım hataları",
    "help": "merhaba|günaydın|iyi akşamlar|ne yapabilirsin|hangi soruları sorabilirim|yardım|sen kimsin|teşekkürler|selam|nasıl kullanılır|bana yardımcı ol|neler yapabiliyorsun|hey",
}

SAMPLES["sales"] += "|pazaryeri performans raporu|kanal performansı|pazaryeri performansları|geçen aya göre satışlarımız|satışlarımız nasıl gidiyor|aylık satışlarımız nasıl|günlük satışlar"
SAMPLES["payouts"] += "|nakit akışımız|nakit akışı özeti|tahmini nakit girişi|nakit akış tahmini"
SAMPLES["anomaly"] += "|olağandışı bir durum|olağandışı durum var mı|anormallik var mı|olağandışı satış değişiklikleri"
SAMPLES["unknown"] = "bugün hava durumu|fıkra anlatır mısın|komik bir fıkra|bir şey anlat|saat kaç|başkent neresi|film önerisi|bana şiir yaz|hangi ülkedesin|hava nasıl olacak|nasıl yemek yaparım|bana yemek öner|bugün maç var mı|tatil günleri|bana bir hikaye yaz|bugün hava yağmurlu mu"

SAMPLES["price"] += "|ürün için kaç tl önerirsin|kaç lira önerirsin|fiyat olarak ne önerirsin|kaç tl önerirsin"

def features(s):
    words = re.findall("[a-z0-9]+", s.translate(str.maketrans("İıĞğÜüŞşÖöÇçâîû", "iigguussoocca iu".replace(" ", ""))).lower())
    return {x[i:i+n] for word in words for x in ["^"+word+"$"] for n in [3,4] for i in range(len(x)-n+1)}

samples = [(q,k) for k,v in SAMPLES.items() for q in v.split("|")]
counts = collections.Counter(g for q,_ in samples for g in sorted(features(q)))
vocab = sorted(g for g,n in counts.items() if n>=2)
rng = np.random.default_rng(42)
x = np.array([[g in f for g in vocab] for f in [features(q) for q,_ in samples]],dtype=float)
y = np.eye(len(SAMPLES))[[list(SAMPLES).index(k) for _,k in samples]]
w = rng.normal(0,.06,(len(vocab),32))
v = rng.normal(0,.15,(32,len(SAMPLES)))
for step in range(450):
    a = x * (rng.random(x.shape)>.16)
    a /= np.maximum(np.linalg.norm(a,axis=1,keepdims=True),1.)
    h = np.tanh(a@w)
    logits = h@v
    p = np.exp(logits-logits.max(axis=1,keepdims=True))
    delta = p/p.sum(axis=1,keepdims=True)-y
    gradient = a.T@((delta@v.T)*(1-h*h))
    w -= .04*(gradient+.005*w)
    v -= .04*(h.T@delta+.005*v)

def quantize(m):
    scale = float(np.abs(m).max()/127)
    return np.rint(m/scale).astype(int).tolist(),scale

model = json.dumps([vocab,list(SAMPLES),quantize(w),quantize(v)],separators=(",",":")).encode()
encoded = base64.b64encode(zlib.compress(model,9)).decode()
path = pathlib.Path(__file__).resolve().parents[1]/"php/src/OmnigoIntentWeights.php"
path.write_text("<?php\ndeclare(strict_types=1);\nnamespace Omnigo;\n\n// Generated by tools/train-omnigo-intent.py. Synthetic training examples only.\nfinal class OmnigoIntentWeights\n{\n    public const DATA = <<<'MODEL'\n"+"\n".join(textwrap.wrap(encoded,96))+"\nMODEL;\n}\n",encoding="utf-8",newline="\n")
print(len(samples),len(vocab),len(encoded))
