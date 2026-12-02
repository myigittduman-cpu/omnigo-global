<?php
declare(strict_types=1);
namespace Omnigo;

/** Sağlayıcının yanıtı veya sırlar hata metnine taşınmaz. */
final class CommerceFailure extends \RuntimeException
{
    public function __construct(string $message,public readonly bool $retry=false,public readonly int $retryAfter=0,public readonly int $status=0)
    {parent::__construct($message);}
}
