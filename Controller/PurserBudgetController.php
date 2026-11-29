<?php

namespace Kanboard\Plugin\Purser\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Purser\Model\BudgetModel;
use Kanboard\Plugin\Purser\Model\VendorResolver;

/**
 * The Budgets page (admin-only through the application ACL in Plugin.php): one soft monthly limit per scope, `all`
 * or a vendor. Every POST checks the CSRF token before it reads the form.
 */
class PurserBudgetController extends BaseController
{
    private const FIELDS = ['scope', 'limit', 'warn_pct_1', 'warn_pct_2'];

    public function index(): void
    {
        $this->render([], [], 200);
    }

    public function save(): void
    {
        $this->checkCSRFForm();
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = $this->request->getRawValue($field);
            $values[$field] = is_string($value) ? $value : '';
        }

        $errors = $this->budgets()->save($values);
        if ($errors !== []) {
            $this->render($values, $errors, 400);
            return;
        }
        $this->flash->success(t('Budget saved.'));
        $this->response->redirect($this->helper->url->to('PurserBudgetController', 'index', ['plugin' => 'Purser']));
    }

    public function remove(): void
    {
        $this->checkCSRFForm();
        $scope = $this->request->getRawValue('scope');
        if (is_string($scope) && $this->budgets()->remove($scope)) {
            $this->flash->success(t('Budget removed.'));
        }
        $this->response->redirect($this->helper->url->to('PurserBudgetController', 'index', ['plugin' => 'Purser']));
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function render(array $values, array $errors, int $status): void
    {
        $this->response->html($this->helper->layout->app('Purser:budgets/index', [
            'title' => t('Purser').' › '.t('Budgets'),
            'budgets' => $this->budgets()->all(),
            'values' => $values + ['scope' => BudgetModel::ALL, 'limit' => '', 'warn_pct_1' => (string) BudgetModel::WARN_1, 'warn_pct_2' => (string) BudgetModel::WARN_2],
            'errors' => $errors,
            'scopes' => array_merge([BudgetModel::ALL], VendorResolver::VENDORS),
        ]), $status);
    }

    private function budgets(): BudgetModel
    {
        return $this->container['purserBudgetModel'];
    }
}
