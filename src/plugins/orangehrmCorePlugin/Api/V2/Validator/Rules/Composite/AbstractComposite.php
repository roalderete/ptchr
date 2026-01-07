<?php
/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace OrangeHRM\Core\Api\V2\Validator\Rules\Composite;

use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules\AbstractRule;
use ReflectionClass;
use ReflectionException;

abstract class AbstractComposite extends AbstractRule
{
    /**
     * @var Rule[]
     */
    protected array $rules;

    /**
     * @param Rule ...$rules
     */
    public function __construct(Rule ...$rules)
    {
        $this->rules = $rules;
    }

    /**
     * @param mixed $input
     * @return bool
     * @throws ReflectionException
     */
    public function validate($input): bool
    {
        $ruleClasses = [];
        foreach ($this->rules as $rule) {
            // instantiate the rule and resolve any inner Rule objects recursively
            $ruleClasses[] = $this->instantiateRuleRecursively($rule);
        }
        $compositeRuleClass = $this->getRuleClass();
        /** @var AbstractComposite $paramValidatorRule */
        $paramValidatorRule = new $compositeRuleClass(...$ruleClasses);
        return $paramValidatorRule->validate($input);
    }

    /**
     * Recursively instantiate an OrangeHRM Rule into the corresponding Respect Validatable instance
     *
     * @param Rule $rule
     * @return object
     * @throws ReflectionException
     */
    private function instantiateRuleRecursively(Rule $rule): object
    {
        $params = $rule->getRuleConstructorParams();
        if (!is_array($params)) {
            $params = [];
        }

        $targetClass = $rule->getRuleClass();

        $resolvedParams = [];

        // If the target class is one of our composite wrapper classes, its constructor
        // expects OrangeHRM Rule objects (not instantiated Respect rules). In that case
        // we should pass the Rule objects directly so the composite can handle them.
        if (is_subclass_of($targetClass, AbstractComposite::class)) {
            foreach ($params as $param) {
                // keep Rule objects as-is
                $resolvedParams[] = $param;
            }

            return (new ReflectionClass($targetClass))->newInstanceArgs($resolvedParams);
        }

        // Otherwise target is a Respect rule: instantiate nested OrangeHRM Rule params into Respect instances
        foreach ($params as $param) {
            if ($param instanceof Rule) {
                $resolvedParams[] = $this->instantiateRuleRecursively($param);
            } else {
                $resolvedParams[] = $param;
            }
        }

        return (new ReflectionClass($targetClass))->newInstanceArgs($resolvedParams);
    }

    /**
     * @return string
     */
    abstract protected function getRuleClass(): string;
}
