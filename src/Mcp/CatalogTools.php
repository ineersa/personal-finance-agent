<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Enum\InstrumentKind;
use App\Finance\Entity\Category;
use App\Finance\Entity\Rule;
use App\Finance\Entity\Source;
use App\Repository\CategoryRepository;
use App\Repository\RuleRepository;
use App\Repository\SourceRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class CatalogTools
{
    private const int LIMIT = 50;

    public function __construct(private EntityManagerInterface $entityManager, private SourceRepository $sources, private CategoryRepository $categories, private RuleRepository $rules, private ValidatorInterface $validator)
    {
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'list_sources', description: 'List accounts and cards with ids, currencies and instrument kinds, 50 per page.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function sources(#[Schema(minimum: 0)] int $offset = 0): array
    {
        $rows = $this->sources->query()->orderBy('record.id')->setFirstResult($offset)->setMaxResults(self::LIMIT + 1)->getQuery()->getResult();

        return ['sources' => array_map($this->summary(...), \array_slice($rows, 0, self::LIMIT)), 'truncated' => \count($rows) > self::LIMIT];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'list_categories', description: 'List categories with ids and descriptions, 50 per page.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function categories(#[Schema(minimum: 0)] int $offset = 0): array
    {
        $rows = $this->categories->findBy([], ['id' => 'ASC'], self::LIMIT + 1, $offset);

        return ['categories' => array_map($this->summary(...), \array_slice($rows, 0, self::LIMIT)), 'truncated' => \count($rows) > self::LIMIT];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'create_source', description: 'Create an account or card. Set a three-letter uppercase currency before importing.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function createSource(string $name, ?string $currency = null, InstrumentKind $instrumentKind = InstrumentKind::Other, ?string $description = null): array
    {
        return $this->save(new Source(trim($name), $description, currency: $currency, instrumentKind: $instrumentKind));
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'edit_source', description: 'Change supplied source fields only. Empty currency or description clears it.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function editSource(int $sourceId, ?string $name = null, ?string $currency = null, ?InstrumentKind $instrumentKind = null, ?string $description = null): array
    {
        $source = $this->source($sourceId);
        $source->name = trim($name ?? $source->name);
        $source->currency = '' === $currency ? null : ($currency ?? $source->currency);
        $source->instrumentKind = $instrumentKind ?? $source->instrumentKind;
        $source->description = '' === $description ? null : ($description ?? $source->description);

        return $this->save($source);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'create_category', description: 'Create a category with optional description and Font Awesome icon classes.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function createCategory(string $name, ?string $description = null, ?string $icon = null): array
    {
        return $this->save(new Category(trim($name), $description, $icon));
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'edit_category', description: 'Change supplied category fields only. Empty description or icon clears it.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function editCategory(int $categoryId, ?string $name = null, ?string $description = null, ?string $icon = null): array
    {
        $category = $this->category($categoryId);
        $category->name = trim($name ?? $category->name);
        $category->description = '' === $description ? null : ($description ?? $category->description);
        $category->icon = '' === $icon ? null : ($icon ?? $category->icon);

        return $this->save($category);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'delete_source', description: 'Delete an unreferenced account or card.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function deleteSource(int $sourceId): array
    {
        $this->delete($this->source($sourceId));

        return ['deleted' => $sourceId];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'delete_category', description: 'Delete an unused category. Move its transactions first.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function deleteCategory(int $categoryId): array
    {
        $this->delete($this->category($categoryId));

        return ['deleted' => $categoryId];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'save_rule', description: 'Save a lasting fact in the owner\'s words, at most 300 characters, such as "ZORVEX is my rent". Only when the owner asks to save it. Without ruleId it is a new rule; with it, the text and source replace the old ones. Pass sourceId when the rule holds for one account or card only; without it the rule is for all.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function saveRule(string $text, ?int $sourceId = null, ?int $ruleId = null): array
    {
        $source = null === $sourceId ? null : $this->source($sourceId);
        $rule = null === $ruleId ? new Rule('') : $this->rule($ruleId);
        $rule->text = trim($text);
        $rule->source = $source;

        return $this->save($rule) + ($this->rules->areTooLong() ? ['warning' => 'All rules together are too long, so imports do not use them. Ask the owner which to shorten or delete.'] : []);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'delete_rule', description: 'Delete a rule. Only when the owner asks for it.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function deleteRule(int $ruleId): array
    {
        $this->delete($this->rule($ruleId));

        return ['deleted' => $ruleId];
    }

    private function rule(int $id): Rule
    {
        return $this->rules->find($id) ?? throw new ToolCallException('ruleId: choose an existing rule.');
    }

    private function source(int $id): Source
    {
        return $this->sources->find($id) ?? throw new ToolCallException('sourceId: choose an existing source.');
    }

    private function category(int $id): Category
    {
        return $this->categories->find($id) ?? throw new ToolCallException('categoryId: choose an existing category.');
    }

    /** @return array<string,mixed> */
    private function save(Source|Category|Rule $record): array
    {
        foreach ($this->validator->validate($record) as $error) {
            // A later tool in the same RPC batch may flush this manager.
            if ($this->entityManager->contains($record)) {
                $this->entityManager->refresh($record);
            }
            throw new ToolCallException($error->getPropertyPath().': '.$error->getMessage());
        }
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        return $this->summary($record);
    }

    /** @return array<string,mixed> */
    private function summary(Source|Category|Rule $record): array
    {
        if ($record instanceof Rule) {
            return ['id' => $record->getId(), 'text' => $record->text, 'source' => $record->source?->name];
        }

        return ['id' => $record->getId(), 'name' => $record->name, 'description' => $record->description] + ($record instanceof Source ? ['currency' => $record->currency, 'instrumentKind' => $record->instrumentKind->value] : ['icon' => $record->icon]);
    }

    private function delete(Source|Category|Rule $record): void
    {
        // The same foreign keys enforce this for EasyAdmin (RestrictReferencedDeletionTrait).
        try {
            $this->entityManager->remove($record);
            $this->entityManager->flush();
        } catch (ForeignKeyConstraintViolationException) {
            throw new ToolCallException('Still referenced. Move linked records before deleting.');
        }
    }
}
