<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Chat\Attachments;
use App\Entity\HatfieldChat;
use App\Entity\User;
use App\Finance\TenantManagers;
use App\Finance\TenantSchema;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** @extends AbstractCrudController<User> */
#[IsGranted('ROLE_ADMIN')]
final class UserCrudController extends AbstractCrudController
{
    use RestrictReferencedDeletionTrait;

    public function __construct(private readonly TenantSchema $schema, private readonly TenantManagers $tenants, private readonly Filesystem $filesystem, private readonly Attachments $attachments)
    {
    }

    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        parent::persistEntity($entityManager, $entityInstance);
        if ($entityInstance instanceof User && !\in_array('ROLE_ADMIN', $entityInstance->getRoles(), true)) {
            $em = $this->schema->provision($entityInstance);
            $this->tenants->release($em);
        }
    }

    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        parent::updateEntity($entityManager, $entityInstance);
        if ($entityInstance instanceof User && !\in_array('ROLE_ADMIN', $entityInstance->getRoles(), true)) {
            $em = $this->schema->provision($entityInstance);
            $this->tenants->release($em);
        }
    }

    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $path = $entityInstance instanceof User ? $this->tenants->path($entityInstance) : null;
        // The database deletes the chats with the account.
        $chats = $entityManager->getRepository(HatfieldChat::class)->findBy(['user' => $entityInstance]);
        parent::deleteEntity($entityManager, $entityInstance);
        foreach ($chats as $chat) {
            $this->attachments->remove($chat->id);
        }
        if (null !== $path) {
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_link(\dirname($file)) || is_link($file) || is_dir($file)) {
                    throw new \RuntimeException('Account deleted but tenant storage could not be removed.');
                }
                $this->filesystem->remove($file);
            }
        }
    }

    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL)->disable(Action::BATCH_DELETE);
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityPermission('ROLE_ADMIN')->setEntityLabelInPlural('Users')->setSearchFields(['email'])->setDefaultSort(['email' => 'ASC']);
    }

    public function configureFields(string $pageName): iterable
    {
        yield EmailField::new('email');
        yield ChoiceField::new('roles')->setChoices(['User' => 'ROLE_USER', 'Administrator' => 'ROLE_ADMIN'])->allowMultipleChoices();
        yield TextField::new('plainPassword', 'New password')->setFormType(PasswordType::class)->onlyOnForms()
            ->setRequired(Crud::PAGE_NEW === $pageName)
            ->setFormTypeOption('mapped', false)
            ->setFormTypeOption('hash_property_path', 'password')
            ->setFormTypeOption('constraints', User::passwordConstraints(Crud::PAGE_NEW === $pageName));
    }
}
