<?php

namespace Kanboard\Plugin\Purser\Controller;

use InvalidArgumentException;
use JsonException;
use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Purser\Model\RateModel;
use Kanboard\Plugin\Purser\Model\VendorResolver;
use RuntimeException;

/**
 * The Rates page (admin-only through the application ACL in Plugin.php). Rates are append-only: the page lists every
 * version and adds new ones, and has no way to change or delete one. It also imports the seed file and reprices the
 * calls stored as unpriced. Every POST checks the CSRF token before it reads the form.
 */
class PurserRateController extends BaseController
{
    private const FIELDS = [
        'vendor', 'model', 'input', 'cache_read', 'cache_write', 'output', 'threshold_tokens', 'input_above', 'output_above',
        'effective_from', 'source_url', 'verified_at',
    ];
    /** Left blank, these are stored as null. */
    private const OPTIONAL = ['threshold_tokens', 'input_above', 'output_above', 'verified_at'];
    /** The threshold column is a 32-bit INT on MariaDB and Postgres. */
    private const THRESHOLD = '/^[1-9]\d{0,8}\z/';

    public function index(): void
    {
        $this->render([], null, 200);
    }

    public function save(): void
    {
        $this->checkCSRFForm();
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = $this->request->getRawValue($field);
            $values[$field] = is_string($value) ? $value : '';
        }

        try {
            $this->rates()->add(self::rate($values));
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->render($values, preg_replace('/^Purser: /', '', $e->getMessage()), 400);
            return;
        }
        $this->flash->success(t('Rate version added.'));
        $this->redirect();
    }

    public function import(): void
    {
        $this->checkCSRFForm();
        try {
            $added = $this->rates()->importSeed();
            $this->flash->success(t('%d seed rates imported.', $added));
        } catch (InvalidArgumentException|RuntimeException|JsonException $e) {
            $this->flash->failure(t('The seed rates were not imported: %s', preg_replace('/^Purser: /', '', $e->getMessage())));
        }
        $this->redirect();
    }

    public function reprice(): void
    {
        $this->checkCSRFForm();
        $priced = $this->container['purserCallModel']->repriceUnpriced();
        $this->flash->success(t('%d unpriced calls priced.', $priced));
        $this->redirect();
    }

    /**
     * The form as add() takes it: blanks in optional fields become null, and a threshold of digits an integer.
     * Anything else passes through unchanged for add() to refuse.
     *
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    private static function rate(array $values): array
    {
        $rate = $values;
        foreach (self::OPTIONAL as $field) {
            if ($rate[$field] === '') {
                $rate[$field] = null;
            }
        }
        if (is_string($rate['threshold_tokens']) && preg_match(self::THRESHOLD, $rate['threshold_tokens']) === 1) {
            $rate['threshold_tokens'] = (int) $rate['threshold_tokens'];
        }

        return $rate;
    }

    /** @param array<string, string> $values */
    private function render(array $values, ?string $error, int $status): void
    {
        $this->response->html($this->helper->layout->app('Purser:rates/index', [
            'title' => t('Purser').' › '.t('Rates'),
            'rates' => $this->rates()->all(),
            'values' => $values + ['verified_at' => gmdate('Y-m-d')] + array_fill_keys(self::FIELDS, ''),
            'error' => $error,
            'vendors' => VendorResolver::VENDORS,
        ]), $status);
    }

    private function redirect(): void
    {
        $this->response->redirect($this->helper->url->to('PurserRateController', 'index', ['plugin' => 'Purser']));
    }

    private function rates(): RateModel
    {
        return $this->container['purserRateModel'];
    }
}
