<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Finance\Entity\Statement;
use App\Import\ImportException;
use App\Import\StatementUpload;
use App\Security\FinanceRecordVoter;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** @extends OwnedCrudController<Statement> */
#[IsGranted(FinanceRecordVoter::ACCESS)]
final class StatementCrudController extends OwnedCrudController
{
    public function __construct(private readonly StatementUpload $uploads)
    {
    }

    public static function getEntityFqcn(): string
    {
        return Statement::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        $upload = Action::new('uploadCsv', 'Upload statement')->linkToRoute('admin_statement_upload')->createAsGlobalAction();
        $processing = Action::new('processing', 'Processing and drafts')->linkToRoute('admin_statement_processing', static fn (Statement $statement): array => ['id' => $statement->getId()]);
        $download = Action::new('download', 'Download')
            ->linkToRoute('app_statement_download', static fn (Statement $statement): array => ['id' => $statement->getId()])
            ->setHtmlAttributes(['data-turbo' => 'false']);

        return parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $upload)
            ->add(Crud::PAGE_INDEX, $processing)
            ->add(Crud::PAGE_DETAIL, $processing)
            ->add(Crud::PAGE_INDEX, $download)
            ->add(Crud::PAGE_DETAIL, $download)
            ->update(Crud::PAGE_INDEX, Action::DELETE, static fn (Action $action): Action => $action->askConfirmation('Permanently delete this statement, its original file and all linked transactions, including approved transactions and unapproved drafts?'))
            ->update(Crud::PAGE_DETAIL, Action::DELETE, static fn (Action $action): Action => $action->askConfirmation('Permanently delete this statement, its original file and all linked transactions, including approved transactions and unapproved drafts?'))
            ->disable(Action::NEW, Action::EDIT);
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('originalFilename');
        yield ChoiceField::new('processingStatus');
        yield AssociationField::new('source');
        yield TextField::new('mediaType')->onlyOnDetail();
        yield IntegerField::new('byteSize')->onlyOnDetail();
        yield DateField::new('statementDate');
        yield DateTimeField::new('uploadedAt');
        yield DateTimeField::new('processedAt');
    }

    public function delete(AdminContext $context): KeyValueStore|Response
    {
        try {
            return parent::delete($context);
        } catch (ImportException $error) {
            $this->addFlash('danger', $error->getMessage());

            return $this->redirectToRoute('admin_statement_detail', ['entityId' => $context->getEntity()->getPrimaryKeyValue()]);
        }
    }

    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof Statement) {
            throw new \LogicException('Expected a statement.');
        }
        $warning = $this->uploads->delete($entityInstance);
        if (null !== $warning) {
            $this->addFlash('warning', $warning);
        }
    }
}
