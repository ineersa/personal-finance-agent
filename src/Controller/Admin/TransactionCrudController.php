<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\Direction;
use App\Enum\ProcessingStatus;
use App\Enum\RecurrenceKind;
use App\Enum\TransactionMeaning;
use App\Finance\Entity\Category;
use App\Finance\Entity\Statement;
use App\Finance\Entity\Transaction;
use App\Form\StatementWorkflowType;
use App\Repository\SourceRepository;
use App\Repository\StatementRepository;
use App\Repository\TransactionRepository;
use App\Security\FinanceRecordVoter;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\SortOrder;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** @extends OwnedCrudController<Transaction> */
#[IsGranted(FinanceRecordVoter::ACCESS)]
final class TransactionCrudController extends OwnedCrudController
{
    private const string UNASSIGNED_CATEGORY = 'Uncategorized (not assigned)';

    private const string DRAFT_STATEMENT = 'draftStatement';

    public function __construct(
        private readonly SourceRepository $sources,
        private readonly RequestStack $requests,
        private readonly StatementRepository $statements,
        private readonly TransactionRepository $transactions,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Transaction::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        $crud = parent::configureCrud($crud);
        if ($this->isDraftReview()) {
            $crud->setDefaultSort(['id' => SortOrder::ASC])->setSearchFields(['description'])->overrideTemplate('crud/index', 'statement/drafts.html.twig');
        }

        return $crud->setFormOptions(['validation_groups' => ['Default', 'approved']]);
    }

    public function configureActions(Actions $actions): Actions
    {
        return parent::configureActions($actions)->disable(Action::NEW);
    }

    public function configureFilters(Filters $filters): Filters
    {
        if ($this->isDraftReview()) {
            $filters->add(ChoiceFilter::new('meaning')->setChoices(TransactionMeaning::cases()))
                ->add(ChoiceFilter::new('recurrence')->setChoices(RecurrenceKind::cases()))
                ->add(ChoiceFilter::new('direction')->setChoices(Direction::cases()));
        }

        return $filters
            ->add(EntityFilter::new('category')->setFormTypeOption('value_type_options.placeholder', self::UNASSIGNED_CATEGORY))
            ->add(EntityFilter::new('source'))
            ->add(DateTimeFilter::new('transactionDate'));
    }

    public function configureFields(string $pageName): iterable
    {
        yield AssociationField::new('statement')->onlyOnDetail();
        yield DateField::new('transactionDate')->setRequired(true);
        // Never use MoneyField or NumberField: they coerce canonical decimal strings.
        yield TextField::new('amount')->setRequired(true)->setTemplatePath('admin/field/money.html.twig');
        yield TextField::new('currency')->setRequired(true);
        yield ChoiceField::new('direction')->setChoices(['Credit' => Direction::Credit, 'Debit' => Direction::Debit])->setRequired(true);
        yield TextareaField::new('description')->setRequired(false)->setFormTypeOption('empty_data', '');
        if (Crud::PAGE_INDEX !== $pageName || $this->isDraftReview()) {
            yield ChoiceField::new('meaning');
            yield ChoiceField::new('recurrence');
        }
        yield AssociationField::new('source')->setSortProperty('name')->renderAsNativeWidget()->setFormTypeOption('choice_label', 'name')
            ->setFormTypeOption('empty_data', static fn (FormInterface $form): never => throw new TransformationFailedException('A transaction source is required.'))
            ->setFormTypeOption('query_builder', fn (): QueryBuilder => $this->sources->query());
        yield AssociationField::new('category')->setSortProperty('name')->renderAsNativeWidget()->setFormTypeOption('choice_label', 'name')
            ->formatValue(static fn (?Category $category): Category|string => $category ?? self::UNASSIGNED_CATEGORY)
            ->setRequired(false);
    }

    public function delete(AdminContext $context): KeyValueStore|Response
    {
        $transaction = $context->getEntity()->getInstance();
        $response = parent::delete($context);
        // Doctrine clears the generated ID after deletion. Preserve unsuccessful
        // native responses instead of redirecting merely because the row is a draft.
        if ($response instanceof RedirectResponse && $transaction instanceof Transaction && $transaction->isDraft && null === $transaction->getId()) {
            return $this->redirectToRoute('admin_transaction_index', [self::DRAFT_STATEMENT => $transaction->statement->getId()]);
        }

        return $response;
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $query = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);
        if (!$this->isDraftReview()) {
            return $query->andWhere('entity.isDraft = false');
        }

        return $query->andWhere('entity.isDraft = true AND entity.statement = :draftStatement')
            ->setParameter(self::DRAFT_STATEMENT, $this->draftStatement());
    }

    public function configureResponseParameters(KeyValueStore $parameters): KeyValueStore
    {
        if (Crud::PAGE_INDEX === $parameters->get('pageName') && $this->isDraftReview()) {
            $statement = $this->draftStatement();
            $parameters->set('statement', $statement);
            $parameters->set('draftCount', $this->transactions->countDrafts($statement));
            $parameters->set('workflowForm', $this->createForm(StatementWorkflowType::class, null, [
                'csrf_token_id' => StatementWorkflowType::tokenId((int) $statement->getId()),
                'action' => $this->generateUrl('admin_statement_processing', ['id' => $statement->getId()]),
            ])->createView());
        }

        return $parameters;
    }

    protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
    {
        $transaction = $context->getEntity()->getInstance();
        $submitButton = $context->getRequest()->request->all()['ea']['newForm']['btn'] ?? Action::SAVE_AND_RETURN;
        if (Action::SAVE_AND_RETURN === $submitButton && $transaction instanceof Transaction && $transaction->isDraft) {
            return $this->redirectToRoute('admin_transaction_index', [self::DRAFT_STATEMENT => $transaction->statement->getId()]);
        }

        return parent::getRedirectResponseAfterSave($context, $action);
    }

    private function isDraftReview(): bool
    {
        return true === $this->requests->getCurrentRequest()?->query->has(self::DRAFT_STATEMENT);
    }

    private function draftStatement(): Statement
    {
        $id = $this->requests->getCurrentRequest()?->query->getInt(self::DRAFT_STATEMENT);
        $statement = $this->statements->find($id ?? throw $this->createNotFoundException());
        if (ProcessingStatus::Completed !== $statement?->processingStatus) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(FinanceRecordVoter::ACCESS, $statement);

        return $statement;
    }
}
