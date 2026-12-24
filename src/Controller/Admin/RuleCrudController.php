<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Finance\Entity\Rule;
use App\Repository\RuleRepository;
use App\Security\FinanceRecordVoter;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** @extends OwnedCrudController<Rule> */
#[IsGranted(FinanceRecordVoter::ACCESS)]
final class RuleCrudController extends OwnedCrudController
{
    private const string ALL_SOURCES = 'All sources';

    public function __construct(private readonly RuleRepository $rules, #[Autowire('%env(LOCAL_MODEL_NAME)%')] private readonly string $localModel)
    {
    }

    public static function getEntityFqcn(): string
    {
        return Rule::class;
    }

    public function createEntity(string $entityFqcn): Rule
    {
        return new Rule('');
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setEntityLabelInSingular('Rule')->setEntityLabelInPlural('Rules')->setSearchFields(['text', 'source.name'])
            ->setHelp(Crud::PAGE_INDEX, match (true) {
                '' === $this->localModel => 'Imports do not use these rules, because no local model is configured.',
                $this->rules->areTooLong() => \sprintf('Imports do not use these rules, because together they are longer than %s characters. Shorten or delete some.', number_format(RuleRepository::MAX_TOTAL_LENGTH)),
                default => 'What is always true about your money. Imports and the chat use it.',
            });
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextareaField::new('text', 'Rule')->setMaxLength(300)->setNumOfRows(3)->setHelp('One short sentence, for example: Transfers to my savings account appear as QTX.');
        yield AssociationField::new('source')->renderAsNativeWidget()->setRequired(false)->setFormTypeOption('placeholder', self::ALL_SOURCES)->setHelp('The account or card it is about.')
            ->formatValue(static fn (mixed $value, ?Rule $rule): string => htmlspecialchars($rule?->source->name ?? self::ALL_SOURCES));
    }
}
