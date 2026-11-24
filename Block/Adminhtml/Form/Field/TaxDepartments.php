<?php

namespace Oxl\Delivery\Block\Adminhtml\Form\Field;

use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;

/**
 * The "tax rate - department" rows in the settings of the carrier
 */
class TaxDepartments extends AbstractFieldArray
{
    /**
     * @return void
     */
    protected function _prepareToRender()
    {
        $this->addColumn('tax_percent', [
            'label' => __('Tax Rate, %'),
            'class' => 'required-entry validate-number validate-zero-or-greater'
        ]);
        $this->addColumn('department', [
            'label' => __('Department')
        ]);
        $this->_addAfter = false;
        $this->_addButtonLabel = __('Add Tax Rate');
    }
}
