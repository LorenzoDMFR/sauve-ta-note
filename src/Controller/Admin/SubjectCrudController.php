<?php

namespace App\Controller\Admin;

use App\Entity\Subject;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * The subjects of each class (added by its admins). Each subject has its own notion list.
 *
 * @extends ClassScopedCrudController<Subject>
 */
final class SubjectCrudController extends ClassScopedCrudController
{
    public static function getEntityFqcn(): string
    {
        return Subject::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Matière')->setEntityLabelInPlural('Matières')
            ->setDefaultSort(['name' => 'ASC']);
    }

    public function configureActions(Actions $actions): Actions
    {
        // A subject used by requests cannot be deleted: deactivate it instead.
        return $actions->disable(Action::DELETE, Action::BATCH_DELETE);
    }

    public function createEntity(string $entityFqcn): Subject
    {
        return new Subject('', $this->defaultClass());
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('name', 'Nom');
        yield $this->classField();
        yield BooleanField::new('isActive', 'Active')->setHelp('Une matière inactive n’est plus proposée.');
    }
}
