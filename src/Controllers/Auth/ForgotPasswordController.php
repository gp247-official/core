<?php

namespace GP247\Core\Controllers\Auth;

use GP247\Core\Controllers\RootAdminController;
use Auth;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController extends RootAdminController
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset emails and
    | includes a trait which assists in sending these notifications from
    | your application to your users. Feel free to explore this trait.
    |
     */

    use SendsPasswordResetEmails;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

    }

    /**
     * Send a reset link to the given user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    public function sendRepostForgotsetLinkEmail(\Illuminate\Http\Request $request)
    {
        $data = $request->all();
        $dataMapping['email'] = 'required|string|email';
        $validator = \Illuminate\Support\Facades\Validator::make($data, $dataMapping);
        if ($validator->fails()) {
            return redirect()->back()
                        ->withErrors($validator)
                        ->withInput();
        }

        // One answer whether or not the address has an account, given before the mail is sent, so
        // neither the text nor the time tells which addresses exist (US-CMP-account-probe-protection).
        $credentials = ['email' => (string) $request->input('email')];
        \GP247\Core\Support\AfterResponse::run(fn () => $this->broker()->sendResetLink($credentials));

        return back()->with('status', gp247_language_quickly(
            'admin.password_reset_sent',
            'If this address has an account, a link to reset the password is on its way.'
        ));
    }

    /**
     * Form forgot password
     * @return [view] 
     */
    public function getForgot()
    {
        if (admin()->user()) {
            return redirect(gp247_route_admin('admin.home'));
        }
        // Cutover (PA-1): render the modern TailAdmin forgot screen in-place at the
        // legacy URL. Presentation only — the form posts to admin.post_forgot, so
        // the SendsPasswordResetEmails backend is unchanged.
        return view('gp247-admin::auth.forgot', [
            'title' => gp247_language_render('admin.password_forgot'),
        ]);
    }
    
    public function redirectPath() {
        return gp247_route_admin('admin.home');
    }

    protected function broker()
    {
        return Password::broker('admin_password');
    }

    protected function guard()
    {
        return Auth::guard('admin');
    }
}
