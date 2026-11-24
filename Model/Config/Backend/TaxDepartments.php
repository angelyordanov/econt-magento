<?php

namespace Oxl\Delivery\Model\Config\Backend;

use Magento\Config\Model\Config\Backend\Serialized\ArraySerialized;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\LocalizedException;
use Oxl\Delivery\Model\TaxDepartments as TaxDepartmentsModel;

/**
 * The "tax rate - department" table is not saved with a tax rate that is not a number or that is listed twice
 */
class TaxDepartments extends ArraySerialized
{
    /**
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $value = $this->getValue();
        if (is_array($value)) {
            unset($value['__empty']);
        }

        $errors = ObjectManager::getInstance()->get(TaxDepartmentsModel::class)->parse($value)['errors'];
        if ($errors) {
            throw new LocalizedException(__('Tax Rate Departments: %1.', implode('; ', $errors)));
        }

        return parent::beforeSave();
    }
}
