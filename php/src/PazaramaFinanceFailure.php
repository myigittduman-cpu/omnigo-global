<?php
declare(strict_types=1);
namespace Omnigo;

/** Sabit ve güvenli servis açıklaması; sağlayıcının yanıt gövdesini taşımaz. */
final class PazaramaFinanceFailure extends SyncFailure
{
    public const MESSAGE='Pazarama finans servisi MER-2 hatası bildirdi. Son doğrulanmış tutarlar korunuyor; servis yeniden denenecek.';
    public const NO_CONTENT='Pazarama finans servisi içerik döndürmedi. Güncel taramada sipariş yok. İlk siparişte veya saatlik kontrolde yeniden sorgulanacak.';

    public function __construct(public readonly bool $noContent=false){parent::__construct(503,3600);}
}
