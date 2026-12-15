<?php

namespace Drupal\access_documentation\Source;

use Drupal\access_documentation\DocsImportException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Reads the documentation from GitHub through the REST API.
 *
 * Every file is fetched at one commit SHA, so a push in the middle of an
 * import cannot mix two versions of the documentation.
 */
class GitHubDocsSource implements DocsSourceInterface {

  const API = 'https://api.github.com';

  /**
   * Constructs a GitHubDocsSource.
   */
  public function __construct(
    protected ClientInterface $httpClient,
    protected KeyRepositoryInterface $keyRepository,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getRevision(): string {
    $config = $this->configFactory->get('access_documentation.settings');
    $branch = implode('/', array_map('rawurlencode', explode('/', (string) $config->get('branch'))));
    $body = $this->request($this->repositoryUrl() . '/commits/' . $branch, 'application/vnd.github+json');
    $sha = json_decode($body, TRUE)['sha'] ?? '';
    if (!is_string($sha) || !preg_match('/^[0-9a-f]{40}$/', $sha)) {
      throw new DocsImportException('GitHub did not return a valid commit SHA.');
    }
    return $sha;
  }

  /**
   * {@inheritdoc}
   */
  public function getFile(string $path, string $revision): string {
    if (!preg_match('/^[0-9a-f]{40}$/', $revision)) {
      throw new DocsImportException('Invalid revision.');
    }
    $segments = explode('/', $path);
    foreach ($segments as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
        throw new DocsImportException("Invalid path $path.");
      }
    }
    $url = $this->repositoryUrl() . '/contents/' . implode('/', array_map('rawurlencode', $segments)) . '?ref=' . $revision;
    return $this->request($url, 'application/vnd.github.raw+json');
  }

  /**
   * Gets the API URL of the configured repository.
   */
  protected function repositoryUrl(): string {
    $repository = (string) $this->configFactory->get('access_documentation.settings')->get('repository');
    if (!preg_match('#^[\w.-]+/[\w.-]+$#', $repository)) {
      throw new DocsImportException('The configured GitHub repository is not in owner/name form.');
    }
    return self::API . '/repos/' . $repository;
  }

  /**
   * Gets the GitHub token from the configured key.
   */
  protected function getToken(): string {
    $name = (string) $this->configFactory->get('access_documentation.settings')->get('github_key');
    $token = $this->keyRepository->getKey($name)?->getKeyValue();
    if (!is_string($token) || trim($token) === '') {
      throw new DocsImportException("The GitHub key '$name' is missing or empty.");
    }
    return trim($token);
  }

  /**
   * Performs a GET request and returns the body of a 200 response.
   *
   * Exception messages never include request headers, so the token cannot
   * leak into logs or output.
   */
  protected function request(string $url, string $accept): string {
    $options = [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->getToken(),
        'Accept' => $accept,
        'User-Agent' => 'access-documentation-importer',
        'X-GitHub-Api-Version' => '2022-11-28',
      ],
      'timeout' => 30,
      'connect_timeout' => 30,
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
    ];
    try {
      $response = $this->httpClient->request('GET', $url, $options);
    }
    catch (GuzzleException) {
      throw new DocsImportException("GitHub request failed: $url");
    }
    $status = $response->getStatusCode();
    if ($status !== 200) {
      throw new DocsImportException("GitHub returned HTTP $status for $url", $status === 404 ? DocsImportException::NOT_FOUND : 0);
    }
    return (string) $response->getBody();
  }

}
