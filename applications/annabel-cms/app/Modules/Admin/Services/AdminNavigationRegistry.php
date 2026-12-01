<?php

namespace Codemonster\Cms\Modules\Admin\Services;

use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleTranslations;
use Codemonster\Cms\Support\InterfaceLocale;

class AdminNavigationRegistry
{
    /** @var array<string, array{id: string, label: string, parent?: string, href?: string, icon?: string, permission?: string, order?: int}>|null */
    private ?array $items = null;
    /** @var array<string, array{\Codemonster\Cms\Modules\Core\ModuleDefinition, string}> */
    private array $localized = [];

    public function __construct(
        private ModuleManager $modules,
        private AuthorizationInterface $authorization,
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string, leadingIcon?: string, href?: string, children?: array<mixed>}>
     */
    public function navigation(): array
    {
        return $this->children($this->items(), null);
    }

    /**
     * @return array<int, array{value: string, label: string, leadingIcon?: string, href?: string, children?: array<mixed>}>
     */
    public function navigationFor(AuthenticatedUser $user): array
    {
        return $this->children($this->items(), null, $user);
    }

    public function label(string $value): ?string
    {
        return $this->items()[$value]['label'] ?? null;
    }

    /**
     * @return array<string, array{id: string, label: string, parent?: string, href?: string, icon?: string, permission?: string, order?: int}>
     */
    private function items(): array
    {
        if ($this->items !== null) {
            return $this->items;
        }

        $items = [];
        $hrefs = [];

        foreach ($this->modules->definitions() as $module) {
            $admin = $module->metadata['admin'] ?? [];

            if (!is_array($admin)) {
                throw new \RuntimeException("Admin configuration must be an array: {$module->name}");
            }

            $navigation = $admin['navigation'] ?? [];

            if (!is_array($navigation)) {
                throw new \RuntimeException("Admin navigation must be an array: {$module->name}");
            }

            foreach ($navigation as $item) {
                $item = $this->parseItem($item, $module->name);
                $id = $item['id'];

                if (isset($items[$id])) {
                    throw new \RuntimeException("Duplicate admin navigation item: {$id}");
                }

                $href = $item['href'] ?? null;

                if ($href !== null && isset($hrefs[$href])) {
                    throw new \RuntimeException("Duplicate admin navigation href: {$href}");
                }

                $items[$id] = $item;
                $settings = $module->metadata['settings'] ?? null;
                if (is_array($settings) && $settings['navigation'] === $id) {
                    $this->localized[$id] = [$module, $settings['navigation_key']];
                }

                if ($href !== null) {
                    $hrefs[$href] = true;
                }
            }
        }

        foreach ($items as $item) {
            $parent = $item['parent'] ?? null;

            if ($parent !== null && !isset($items[$parent])) {
                throw new \RuntimeException("Admin navigation parent is missing: {$parent}");
            }
        }

        $this->assertNoCycles($items);

        return $this->items = $items;
    }

    /**
     * @return array{id: string, label: string, parent?: string, href?: string, icon?: string, permission?: string, order?: int}
     */
    private function parseItem(mixed $item, string $module): array
    {
        if (!is_array($item)) {
            throw new \RuntimeException("Admin navigation item must be an array: {$module}");
        }

        $id = $item['id'] ?? null;
        $label = $item['label'] ?? null;
        $parent = $item['parent'] ?? null;
        $href = $item['href'] ?? null;
        $icon = $item['icon'] ?? null;
        $permission = $item['permission'] ?? null;
        $order = $item['order'] ?? 0;

        if (!is_string($id) || $id === '' || !is_string($label) || $label === '') {
            throw new \RuntimeException("Admin navigation item requires id and label: {$module}");
        }

        if ($parent !== null && (!is_string($parent) || $parent === '')) {
            throw new \RuntimeException("Admin navigation parent must be a non-empty string: {$module}");
        }

        if ($href !== null && (!is_string($href) || $href === '')) {
            throw new \RuntimeException("Admin navigation href must be a non-empty string: {$module}");
        }

        if ($icon !== null && (!is_string($icon) || $icon === '')) {
            throw new \RuntimeException("Admin navigation icon must be a non-empty string: {$module}");
        }

        if ($permission !== null && (!is_string($permission) || $permission === '')) {
            throw new \RuntimeException("Admin navigation permission must be a non-empty string: {$module}");
        }

        if (!is_int($order)) {
            throw new \RuntimeException("Admin navigation order must be an integer: {$module}");
        }

        return array_filter([
            'id' => $id,
            'label' => $label,
            'parent' => $parent,
            'href' => $href,
            'icon' => $icon,
            'permission' => $permission,
            'order' => $order,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, array{id: string, label: string, parent?: string, href?: string, icon?: string, permission?: string, order?: int}> $items
     */
    private function assertNoCycles(array $items): void
    {
        $states = [];

        $visit = function (string $id) use (&$visit, &$states, $items): void {
            if (($states[$id] ?? null) === 'complete') {
                return;
            }

            if (($states[$id] ?? null) === 'visiting') {
                throw new \RuntimeException("Circular admin navigation detected at: {$id}");
            }

            $states[$id] = 'visiting';
            $parent = $items[$id]['parent'] ?? null;

            if ($parent !== null) {
                $visit($parent);
            }

            $states[$id] = 'complete';
        };

        foreach (array_keys($items) as $id) {
            $visit($id);
        }
    }

    /**
     * @param array<string, array{id: string, label: string, parent?: string, href?: string, icon?: string, permission?: string, order?: int}> $items
     * @return array<int, array{value: string, label: string, leadingIcon?: string, href?: string, children?: array<mixed>}>
     */
    private function children(array $items, ?string $parent, ?AuthenticatedUser $user = null): array
    {
        $children = array_filter(
            $items,
            static fn (array $item): bool => ($item['parent'] ?? null) === $parent,
        );

        uasort($children, static fn (array $left, array $right): int => [
            $left['order'] ?? 0,
            $left['id'],
        ] <=> [
            $right['order'] ?? 0,
            $right['id'],
        ]);

        $result = [];
        foreach ($children as $item) {
            $permission = $item['permission'] ?? null;

            if ($permission !== null && $user !== null && $this->authorization->denies($user, $permission)) {
                continue;
            }

            $nested = $this->children($items, $item['id'], $user);

            if (!isset($item['href']) && $nested === []) {
                continue;
            }

            $entry = [
                'value' => $item['id'],
                'label' => $item['label'],
            ];
            if (isset($this->localized[$item['id']])) {
                [$module, $key] = $this->localized[$item['id']];
                $entry['label'] = ModuleTranslations::get($module, InterfaceLocale::admin($user?->adminLocale), $key);
            }

            if (isset($item['icon'])) {
                $entry['leadingIcon'] = $item['icon'];
            }

            if (isset($item['href'])) {
                $entry['href'] = $item['href'];
            }

            if ($nested !== []) {
                $entry['children'] = $nested;
            }

            $result[] = $entry;
        }

        return $result;
    }
}
