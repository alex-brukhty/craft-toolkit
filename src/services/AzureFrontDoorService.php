<?php

namespace alexbrukhty\crafttoolkit\services;

use Craft;
use alexbrukhty\crafttoolkit\Toolkit;
use alexbrukhty\crafttoolkit\models\Settings;
use craft\events\RegisterCacheOptionsEvent;
use craft\helpers\App;
use craft\helpers\Json;
use craft\utilities\ClearCaches;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use yii\base\Event;

/**
 * Purges Azure Front Door (Standard/Premium) through the Azure Resource Manager API.
 *
 * Authenticates as an app registration (service principal) with the client credentials flow.
 * The app needs a role on the Front Door profile that grants
 * `Microsoft.Cdn/profiles/afdEndpoints/purge/action`, such as CDN Endpoint Contributor.
 *
 * Classic Front Door (`Microsoft.Network/frontDoors`) is not supported.
 */
class AzureFrontDoorService implements CdnPurgerInterface
{
    public const MANAGEMENT_BASE_URL = 'https://management.azure.com/';
    public const LOGIN_BASE_URL = 'https://login.microsoftonline.com/';
    public const API_VERSION = '2024-02-01';

    private const MAX_PATHS_PER_PURGE = 100;
    private const TOKEN_CACHE_KEY = '_toolkit-azure-front-door-token';

    private ?Client $_client = null;

    public bool $enabled;
    private string $tenantId;
    private string $clientId;
    private string $clientSecret;
    private string $subscriptionId;
    private string $resourceGroup;
    private string $profile;
    private string $endpoint;

    public function __construct()
    {
        $settings = $this->getSettings();

        $this->enabled = $settings->getCdnPurgeProvider() === Settings::CDN_PURGE_AZURE_FRONT_DOOR;
        $this->tenantId = (string)App::parseEnv($settings->azureTenantId);
        $this->clientId = (string)App::parseEnv($settings->azureClientId);
        $this->clientSecret = (string)App::parseEnv($settings->azureClientSecret);
        $this->subscriptionId = (string)App::parseEnv($settings->azureSubscriptionId);
        $this->resourceGroup = (string)App::parseEnv($settings->azureResourceGroup);
        $this->profile = (string)App::parseEnv($settings->azureFrontDoorProfile);
        $this->endpoint = (string)App::parseEnv($settings->azureFrontDoorEndpoint);
    }

    public function getSettings(): Settings
    {
        return Toolkit::getInstance()->getSettings();
    }

    public function registerClearCaches(): void
    {
        Event::on(ClearCaches::class, ClearCaches::EVENT_REGISTER_CACHE_OPTIONS,
            function(RegisterCacheOptionsEvent $event) {
                $event->options[] = [
                    'key' => '_toolkit-azure-front-door',
                    'label' => 'Azure Front Door Purge Endpoint',
                    'action' => [$this, 'purgeEverything'],
                ];
            }
        );
    }

    public function isConfigured(): bool
    {
        return $this->enabled
            && $this->tenantId
            && $this->clientId
            && $this->clientSecret
            && $this->subscriptionId
            && $this->resourceGroup
            && $this->profile
            && $this->endpoint;
    }

    public function getClient(): ?Client
    {
        if ($this->_client === null && $this->isConfigured()) {
            $this->_client = Craft::createGuzzleClient([
                'base_uri' => self::MANAGEMENT_BASE_URL,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
            ]);
        }

        return $this->_client;
    }

    public function purgeEverything(): mixed
    {
        return $this->purgePaths(['/*']);
    }

    public function purgeUrls(array $urls = []): mixed
    {
        $paths = [];

        foreach ($urls as $url) {
            $path = parse_url($url, PHP_URL_PATH);
            $paths[] = $path ?: '/';
        }

        return $this->purgePaths(array_values(array_unique($paths)));
    }

    /**
     * Purges paths on every domain attached to the endpoint. Front Door purges are asynchronous
     * and can take several minutes to reach every POP, so a 202 only means the request was accepted.
     *
     * @param string[] $paths Paths starting with `/`, optionally ending in `/*`
     */
    public function purgePaths(array $paths): mixed
    {
        if (!$this->getClient() || count($paths) === 0) {
            return null;
        }

        if (count($paths) > self::MAX_PATHS_PER_PURGE) {
            foreach (array_chunk($paths, self::MAX_PATHS_PER_PURGE) as $chunk) {
                $this->purgePaths($chunk);
            }
            return null;
        }

        $token = $this->getAccessToken();

        if (!$token) {
            return $this->_failureResponse('Could not get an Azure access token');
        }

        try {
            $response = $this->getClient()->post($this->getPurgeUri(), [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'body' => Json::encode(['contentPaths' => $paths]),
            ]);

            if (!in_array($response->getStatusCode(), [200, 202], true)) {
                return $this->_failureResponse(sprintf(
                    'Purge request failed (%s): %s',
                    $response->getStatusCode(),
                    $response->getBody()->getContents()
                ));
            }

            Craft::warning(sprintf('Purge accepted: %s', implode(',', $paths)), 'azure-front-door-purger');

            return (object)[
                'success' => true,
                'result' => $paths,
            ];
        } catch (RequestException $exception) {
            if ($exception->getResponse()?->getStatusCode() === 401) {
                Craft::$app->getCache()->delete($this->getTokenCacheKey());
            }

            return $this->_failureResponse(sprintf(
                "Purge failed.\n- paths: %s\n- %s",
                implode(',', $paths),
                $this->_getExceptionReason($exception)
            ));
        } catch (GuzzleException $exception) {
            return $this->_failureResponse('Purge failed: ' . $exception->getMessage());
        }
    }

    private function getPurgeUri(): string
    {
        return sprintf(
            'subscriptions/%s/resourceGroups/%s/providers/Microsoft.Cdn/profiles/%s/afdEndpoints/%s/purge?api-version=%s',
            rawurlencode($this->subscriptionId),
            rawurlencode($this->resourceGroup),
            rawurlencode($this->profile),
            rawurlencode($this->endpoint),
            self::API_VERSION
        );
    }

    /**
     * Keyed by tenant and app, so changed credentials don't reuse an old token.
     */
    private function getTokenCacheKey(): array
    {
        return [self::TOKEN_CACHE_KEY, $this->tenantId, $this->clientId];
    }

    /**
     * Gets an Azure Resource Manager token, cached until shortly before it expires.
     */
    private function getAccessToken(): ?string
    {
        $cache = Craft::$app->getCache();
        $cacheKey = $this->getTokenCacheKey();

        $token = $cache->get($cacheKey);
        if ($token) {
            return $token;
        }

        try {
            $response = Craft::createGuzzleClient()->post(
                self::LOGIN_BASE_URL . rawurlencode($this->tenantId) . '/oauth2/v2.0/token',
                [
                    'form_params' => [
                        'grant_type' => 'client_credentials',
                        'client_id' => $this->clientId,
                        'client_secret' => $this->clientSecret,
                        'scope' => self::MANAGEMENT_BASE_URL . '.default',
                    ],
                ]
            );
        } catch (RequestException $exception) {
            // The token endpoint's error body describes the failure without echoing the secret
            Craft::warning('Token request failed: ' . $this->_getExceptionReason($exception), 'azure-front-door-purger');
            return null;
        } catch (GuzzleException $exception) {
            Craft::warning('Token request failed: ' . $exception->getMessage(), 'azure-front-door-purger');
            return null;
        }

        $body = Json::decode($response->getBody()->getContents());
        $token = $body['access_token'] ?? null;

        if (!$token) {
            return null;
        }

        $ttl = max(60, (int)($body['expires_in'] ?? 3600) - 300);
        $cache->set($cacheKey, $token, $ttl);

        return $token;
    }

    private function _failureResponse(string $message): object
    {
        Craft::warning($message, 'azure-front-door-purger');

        return (object)[
            'success' => false,
            'message' => $message,
            'result' => [],
        ];
    }

    private function _getExceptionReason(RequestException $exception): string
    {
        if ($exception->hasResponse()) {
            return $exception->getResponse()->getBody()->getContents();
        }

        return $exception->getMessage();
    }
}
