<?php
declare(strict_types=1);
namespace Omnigo;

/** Sabit ve güvenli servis açıklaması; sağlayıcının yanıt gövdesini taşımaz. */
final class PazaramaFinanceFailure extends SyncFailure
{
    public const MESSAGE='Pazarama finans servisi MER-2 hatası bildirdi. Son doğrulanmış tutarlar korunuyor; servis yeniden denenecek.';
    public function __construct(){parent::__construct(503,3600);}
}
