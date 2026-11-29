<?php

namespace Kanboard\Plugin\Purser\Test;

use DOMDocument;
use DOMXPath;
use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Middleware\ApplicationAuthorizationMiddleware;
use Kanboard\Plugin\Purser\Plugin;

/**
 * Drives a Purser admin page the way a browser does: a GET, or a form POST with or without a valid CSRF token,
 * through the router, the real application ACL and Kanboard's 403 handling.
 */
trait PurserAdminRequests
{
    private Plugin $plugin;
    private int $status = 0;
    private string $html = '';
    private ?string $redirect = null;

    private function setUpPurser(): void
    {
        (new Loader($this->container))->loadSchema('Purser');
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        $this->loginAs(1);

        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function ($html, $status = 200): void {
            $this->html = (string) $html;
            $this->status = $status;
        });
        $response->method('redirect')->willReturnCallback(function ($url): void {
            $this->redirect = (string) $url;
            $this->status = 302;
        });
        $this->container['response'] = $response;
    }

    private function loginAs(int $userId): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($userId);
        $this->container['memoryCache']->flush();
    }

    private function loginAsRole(string $role): void
    {
        $this->loginAs((int) $this->container['userModel']->create(['username' => 'someone-'.$role, 'role' => $role]));
    }

    /**
     * @param array<string, mixed>|null $post null for a GET
     * @param string|null|false $token the CSRF token to send; null sends a valid one, false sends none
     */
    private function send(string $controller, string $action, ?array $post = null, string|null|false $token = null): void
    {
        $this->html = '';
        $this->status = 0;
        $this->redirect = null;
        if ($post !== null && $token !== false) {
            $post['csrf_token'] = $token ?? $this->container['token']->getCSRFToken();
        }
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST', 'REQUEST_URI' => '/index.php', 'SCRIPT_NAME' => '/index.php'],
            ['plugin' => 'Purser', 'controller' => $controller, 'action' => $action],
            $post ?? [],
            [],
            [],
        );
        $this->container['router']->dispatch();

        $runner = new class($this->container) extends Runner {
            protected function executeMiddleware(): void
            {
                (new ApplicationAuthorizationMiddleware($this->container))->execute();
            }
        };
        $this->plugin->onStartup();
        $runner->execute();
    }

    private function xpath(): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($this->html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function text(string $query): string
    {
        return trim(preg_replace('/\s+/', ' ', $this->xpath()->evaluate('string('.$query.')')));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table): array
    {
        return $this->container['db']->getConnection()->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function flashed(string $type): string
    {
        return (string) $this->container['flash']->getMessage($type);
    }
}
