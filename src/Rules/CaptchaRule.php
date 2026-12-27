<?php

namespace GP247\Core\Rules;

use Illuminate\Contracts\Validation\Rule;

class CaptchaRule implements Rule
{
    /**
     * Create a new rule instance.
     *
     * @return void
     */


    public $captchaMethod;

    public function __construct()
    {
        $this->captchaMethod = gp247_captcha_method();
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        if (!$this->captchaMethod) {
            return false;
        }
        try {
            return (bool) $this->captchaMethod->validate((string) $value);
        } catch (\Throwable $e) {
            // The captcha service could not be asked: not proven, and no error page either.
            gp247_report('[gp247 captcha] ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message()
    {
        if ($this->captchaMethod) {
            return $this->captchaMethod->msgError();
        } else {
            return 'Method captchat empty!';
        }
    }
}
