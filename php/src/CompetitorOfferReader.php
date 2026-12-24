<?php
declare(strict_types=1);
namespace Omnigo;

/** Background worker only. Resolve product IDs and credentials for the same company on each read. */
final class CompetitorOfferReader
{
    private const IMPORTED = ['trendyol', 'hepsiburada', 'koctas'];
    private const DIRECT = ['amazontr', 'teknosa', 'mediamarkt'];

    public function __construct(
        private readonly Database $db,
        private readonly int $company,
        private readonly StockGatewayHttp $http = new StockGatewayHttp(),
        private readonly ?\Closure $loadConnection = null
    ) {
        if ($company <= 0) throw new \InvalidArgumentException('Invalid company.');
    }

    /**
     * @param list<string> $listingKeys
     * @return array<string,array> Read-only summaries by inventory listing key.
     * @throws SyncFailure Never treat a failed batch as an empty market.
     */
    public function read(string $provider, array $listingKeys, int $deadline, bool $allowPartial = false): array
    {
        if (!in_array($provider, self::IMPORTED, true) && !in_array($provider, self::DIRECT, true)) {
            throw new SyncFailure(422);
        }
        $limit = $provider === 'amazontr' && !$allowPartial ? 1 : 10;
        if (!$listingKeys || !array_is_list($listingKeys) || count($listingKeys) > $limit) throw new SyncFailure(422);
        foreach ($listingKeys as $key) {
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) throw new SyncFailure(422);
        }
        $deadline = min(time() + 20, $deadline);
        self::checkTime($deadline);
        try {
            $ids = $this->products($provider, $listingKeys);
            $config = $this->connection($provider);
            self::checkTime($deadline);
            $batch = $provider === 'amazontr' && count($ids) > 1;
            if ($batch && count(array_unique($ids)) !== count($ids)) throw new SyncFailure(409);
            $missing = [];
            [$data, $seller, $account] = $this->fetch($provider, $config, array_values(array_unique($ids)), $deadline, $missing);
            if ($missing && !$allowPartial) throw new SyncFailure(502);
            self::checkTime($deadline);
            $name = is_string($config['storeName'] ?? null) ? $config['storeName'] : null;
            $result = [];
            foreach ($ids as $key => $id) {
                // A missing SKU has no observation. Do not clear or refresh its old entry.
                if (isset($missing[$id])) continue;
                $result[$key] = CompetitorOfferSummary::summarize($provider, $batch ? $data[$id] : $data,
                    $id, $seller, $name, $account);
                if ($allowPartial) $result[$key]['listingChecked'] = true;
            }
            return $result;
        } catch (SyncFailure $e) {
            throw $e;
        } catch (MarketplaceStockFailure $e) {
            throw new SyncFailure($e->httpStatus ?: 502, $e->retryAfter);
        } catch (\InvalidArgumentException|\DomainException|HttpError) {
            throw new SyncFailure(422);
        } catch (\Throwable) {
            // Avoid exposing response bodies, authorization headers, or database details.
            throw new SyncFailure(503);
        }
    }

    private static function checkTime(int $deadline): void
    {
        if (time() >= $deadline) throw new SyncFailure(408);
    }

    /** Trendyol variant barcodes can be seller-defined and need not be GTINs. */
    public static function trendyolBarcode(array $row, array $evidence): ?string
    {
        $barcode = $evidence['barcode'] ?? '';
        if ($barcode !== '') return is_string($barcode) ? $barcode : null;
        $id = $row['remote_id'] ?? null;
        if (!is_string($id) || $id === '' || str_starts_with($id, 'order-sku:')
            || ($evidence['identityVerified'] ?? false) !== true
            || !empty($evidence['deleted']) || !empty($evidence['catalogRemoved'])
            || ($row['listing_key'] ?? null) !== hash('sha256', $id)
            || ($evidence['sourceBarcode'] ?? $id) !== $id) return null;
        return $id;
    }

    private function products(string $provider, array $keys): array
    {
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $rows = $this->db->all("SELECT listing_key,sku,evidence,remote_id FROM inventory_listings
            WHERE company_id=? AND provider=? AND listing_key IN ($marks)
            AND remote_id NOT LIKE 'order-sku:%' AND source_quantity>0",
            [$this->company, MarketplaceCatalog::LABELS[$provider], ...$keys]);
        if (count($rows) !== count($keys)) throw new SyncFailure(404);
        $ids = [];
        foreach ($rows as $row) {
            $evidence = json_decode($row['evidence'], true, 64, JSON_THROW_ON_ERROR);
            if (!in_array($evidence['saleActive'] ?? null, [1,true], true)) throw new SyncFailure(409);
            $id = match ($provider) {
                'trendyol' => self::trendyolBarcode($row, $evidence),
                'hepsiburada' => $evidence['sourceCatalogId'] ?? null,
                'amazontr' => $row['sku'],
                default => $evidence['displayIdentifiers']['catalogId'] ?? $evidence['invoiceCatalogId'] ?? null,
            };
            if (!is_string($id) || trim($id) !== $id || strlen($id) > 180 || in_array($id, ['', '.', '..'], true)
                || preg_match('/[,\x00-\x1F\x7F]/', $id)) throw new SyncFailure(422);
            $ids[$row['listing_key']] = $id;
        }
        return $ids;
    }

    private function connection(string $provider): array
    {
        $import = in_array($provider, self::IMPORTED, true);
        if ($import) {
            $enabled = false;
            foreach ($this->db->all("SELECT payload FROM records WHERE company_id=? AND kind='channels'", [$this->company]) as $row) {
                $channel = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
                if (($channel['name'] ?? '') !== MarketplaceCatalog::LABELS[$provider]) continue;
                $enabled = ($channel['status'] ?? null) === 'active' && empty($channel['hidden'])
                    && ($provider !== 'trendyol' || !empty($channel['selected']));
                break;
            }
            if (!$enabled) throw new SyncFailure(403);
        }
        $config = match (true) {
            $this->loadConnection !== null => ($this->loadConnection)($this->company, $provider),
            $import => (new IntegrationVault($this->db, dirname(__DIR__).'/storage/backup.key'))->get($this->company, $provider),
            default => (new DirectMarketplaceStore($this->db))->read($this->company, $provider)['fields'] ?? null,
        };
        if (!$config || !empty($config['hidden']) || !empty($config['removed'])
            || (array_key_exists('enabled', $config) ? !$config['enabled'] : $import)
            || ($config['environment'] ?? 'production') !== 'production') throw new SyncFailure(403);
        return $import ? $config : DirectMarketplaceConnections::validate($provider, $config) + $config;
    }

    private static function credential(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[\x21-\x7E]{1,4096}$/D', $value)) throw new SyncFailure(422);
        return $value;
    }

    private function amazonBatch(array $ids,array $headers,int $deadline,array &$missing): array
    {
        $requests = array_map(static fn(string $sku):array=>[
            'uri'=>'/products/pricing/v0/listings/'.rawurlencode($sku).'/offers',
            'method'=>'GET','MarketplaceId'=>'A33AVAJ2PDY3EV','ItemCondition'=>'New',
        ],$ids);
        $reply = $this->http->request('POST','https://sellingpartnerapi-eu.amazon.com/batches/products/pricing/v0/listingOffers',
            $headers,['requests'=>$requests],$deadline,writes:false);
        $responses = $reply['responses'] ?? null;
        if (!is_array($responses) || !array_is_list($responses) || count($responses)>count($ids)) throw new SyncFailure(502);
        $seen = $valid = [];
        foreach ($responses as $entry) {
            $payload = $entry['body']['payload'] ?? null;
            $identifier = $payload['Identifier'] ?? null;
            $sku = $payload['SKU'] ?? $identifier['SellerSKU'] ?? null;
            if (!is_string($sku) || !in_array($sku,$ids,true)) continue;
            if (isset($seen[$sku])) {
                unset($valid[$sku]);
                continue;
            }
            $seen[$sku] = true;
            if (($entry['status']['statusCode'] ?? null) !== 200 || !empty($entry['body']['errors'])
                || ($identifier['MarketplaceId'] ?? null) !== 'A33AVAJ2PDY3EV'
                || ($identifier['SellerSKU'] ?? $sku) !== $sku || ($payload['status'] ?? 'Success') !== 'Success'
                || !is_array($payload['Offers'] ?? null) || !array_is_list($payload['Offers'])
                || count(array_filter($payload['Offers'],'is_array')) !== count($payload['Offers'])) continue;
            $valid[$sku] = $entry['body'];
        }
        if (!$valid) throw new SyncFailure(502);
        $missing = array_diff_key(array_fill_keys($ids,true),$valid);
        return $valid;
    }

    /** @return array{array,?string,?string} */
    private function fetch(string $provider, array $config, array $ids, int $deadline, array &$missing): array
    {
        if ($provider === 'amazontr') {
            // No token cache shared across companies.
            $auth = $this->http->amazonAccessToken([
                'grant_type' => 'refresh_token', 'client_id' => $config['clientId'],
                'client_secret' => $config['clientSecret'], 'refresh_token' => $config['refreshToken'],
            ], $deadline);
            self::checkTime($deadline);
            $token = self::credential($auth['access_token'] ?? null);
            $headers = ['x-amz-access-token: '.$token, 'x-amz-date: '.gmdate('Ymd\THis\Z'),
                'User-Agent: OmnigoGlobal/1.0 (Language=PHP)'];
            if (count($ids)>1) {
                return [$this->amazonBatch($ids,$headers,$deadline,$missing),$config['sellerId'] ?? null,null];
            }
            $url = 'https://sellingpartnerapi-eu.amazon.com/products/pricing/v0/listings/'.rawurlencode($ids[0])
                .'/offers?MarketplaceId=A33AVAJ2PDY3EV&ItemCondition=New';
            $response = $this->http->request('GET', $url, $headers, null, $deadline);
            $payload = $response['payload'] ?? null;
            if (!is_array($payload) || ($payload['status'] ?? 'Success') !== 'Success'
                || !is_array($payload['Offers'] ?? null) || !array_is_list($payload['Offers'])
                || count(array_filter($payload['Offers'],'is_array')) !== count($payload['Offers'])
                || ($payload['Identifier']['MarketplaceId'] ?? 'A33AVAJ2PDY3EV') !== 'A33AVAJ2PDY3EV'
                || ($payload['SKU'] ?? $ids[0]) !== $ids[0]
                || ($payload['Identifier']['SellerSKU'] ?? $ids[0]) !== $ids[0]) throw new SyncFailure(502);
            return [$response, $config['sellerId'] ?? null, null];
        }
        if ($provider === 'trendyol') {
            $seller = StockGatewayReceipt::seller($config['supplierId'] ?? null);
            $auth = self::credential($config['apiKey'] ?? null).':'.self::credential($config['apiSecret'] ?? null);
            $url = 'https://apigw.trendyol.com/integration/product/sellers/'.$seller.'/products/buybox-information';
            $data = $this->http->request('POST', $url, ['Authorization: Basic '.base64_encode($auth),
                'User-Agent: '.$seller.' - OmnigoGlobal'], ['barcodes' => $ids], $deadline);
            $group = 'buyboxInfo';
            $field = 'barcode';
        } elseif ($provider === 'hepsiburada') {
            $hb = HepsiburadaCredentials::fromArray($config);
            $seller = $hb->merchantId;
            $url = HepsiburadaEnvironment::Production->listingOrigin().'/buybox-orders/merchantid/'
                .$seller.'?skuList='.rawurlencode(implode(',', $ids));
            $data = $this->http->request('GET', $url, ['Authorization: Basic '.base64_encode($hb->username.':'.$hb->serviceKey),
                'User-Agent: '.$hb->userAgent], null, $deadline);
            $group = 'variants';
            $field = 'sku';
        } else {
            $host = match ($provider) {
                'koctas' => 'https://koctas.mirakl.net',
                'teknosa' => 'https://teknosatr-prod.mirakl.net',
                'mediamarkt' => $config['apiHost'],
            };
            $seller = StockGatewayReceipt::seller($config['shopId'] ?? null);
            $url = $host.'/api/products/offers?'.http_build_query(['product_ids' => implode(',', $ids),
                'all_offers' => 'true', 'shop_id' => $seller], '', '&', PHP_QUERY_RFC3986);
            $data = $this->http->request('GET', $url, ['Authorization: '.self::credential($config['apiKey'] ?? null)], null, $deadline);
            $group = 'products';
            $field = 'product_sku';
        }

        if (!is_array($data[$group] ?? null) || !array_is_list($data[$group])) throw new SyncFailure(502);
        $pending = array_fill_keys($ids, true);
        $seen = $valid = [];
        foreach ($data[$group] as $product) {
            $id = $product[$field] ?? null;
            if ((!is_int($id) && !is_string($id)) || !isset($pending[$id]) || isset($seen[$id])) throw new SyncFailure(502);
            $seen[$id] = true;
            if ($provider === 'trendyol') {
                if (!is_numeric($product['buyboxPrice'] ?? null) || $product['buyboxPrice'] <= 0) continue;
            } else {
                $offers = $product[$provider === 'hepsiburada' ? 'buyboxOrders' : 'offers'] ?? null;
                if (!is_array($offers) || !array_is_list($offers)
                    || count(array_filter($offers,'is_array')) !== count($offers)) continue;
            }
            $valid[] = $product;
            unset($pending[$id]);
        }
        if (!$valid) throw new SyncFailure(502);
        $data[$group] = $valid;
        $missing = $pending;
        if ($provider === 'hepsiburada' && count($ids) >= 2) {
            // Cross-check the tenant label against distinct SKUs in this authenticated merchant batch.
            $company = $this->db->one('SELECT name FROM companies WHERE id=?', [$this->company]);
            $normalize = static fn(string $s): string => preg_replace('/[\s._-]+/u', '',
                mb_strtolower(strtr($s, ['İ'=>'i','ı'=>'i','Ğ'=>'g','ğ'=>'g','Ç'=>'c','ç'=>'c',
                    'Ş'=>'s','ş'=>'s','Ü'=>'u','ü'=>'u','Ö'=>'o','ö'=>'o']), 'UTF-8'));
            $expected = $normalize($company['name'] ?? '');
            $matches = [];
            if (strlen($expected) >= 5) {
                foreach ($data['variants'] as $variant) {
                    foreach ($variant['buyboxOrders'] as $order) {
                        $label = $order['merchantName'] ?? null;
                        if (!is_string($label) || $normalize($label) !== $expected) continue;
                        if (isset($order['merchantId']) && strcasecmp((string)$order['merchantId'], $seller) !== 0) {
                            return [$data, $seller, null];
                        }
                        $matches[trim($label)][$variant['sku']] = true;
                    }
                }
            }
            if (count($matches) === 1 && count(current($matches)) >= 2) {
                return [$data, $seller, (string)array_key_first($matches)];
            }
        }
        if ($group === 'products') {
            foreach ($data['products'] as $product) {
                foreach ($product['offers'] as $offer) {
                    if (!isset($offer['shop_id']) && !empty($offer['shop_name'])) {
                        $account = $this->http->request('GET', $host.'/api/account?shop_id='.rawurlencode((string)$seller),
                            ['Authorization: '.self::credential($config['apiKey'] ?? null)], null, $deadline);
                        if ((string)($account['shop_id'] ?? '') !== (string)$seller) throw new SyncFailure(403);
                        return [$data, $seller, is_string($account['shop_name'] ?? null) ? $account['shop_name'] : null];
                    }
                }
            }
        }
        return [$data, $seller, null];
    }
}
