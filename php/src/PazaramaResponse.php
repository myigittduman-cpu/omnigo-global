<?php
declare(strict_types=1);
namespace Omnigo;

/** Recognize observed provider envelopes without converting a finance failure to a zero balance. */
final class PazaramaResponse
{
    public static function emptyQuestions(array $response,int $page): bool
    {
        return $page===1&&($response['success']??null)===true
            &&is_bool($response['fromCache']??null)
            &&!array_key_exists('data',$response)
            &&!array_diff(array_keys($response),['success','fromCache']);
    }

    public static function checkFinance(array $response): void
    {
        if(($response['success']??null)===false&&($response['messageCode']??null)==='MER-2'){
            // HTTP 200 only describes the gateway. Its accounting call did not succeed.
            // No response text or private identifiers are persisted or exposed.
            $message=$response['message']??null;
            $noContent=($response['data']??null)===null && is_string($message)
                && preg_match('/\breason\s*[:=]?\s*no content\b/i',$message)===1;
            throw new PazaramaFinanceFailure($noContent);
        }
    }
}
