{{--
    "Confirm it is you" box of the screens using ConfirmsAccessChange (admin accounts, the
    administrator role, mail server).

    @aidlc-unit rbac
    @aidlc-story US-RBAC-confirm-password-before-access-change
    @aidlc-adr personal-data-registry_shared-step-up
--}}
<x-gp247::step-up-box :open="$stepUpOpen" :needs-code="$this->stepUpAsksCode()" :error="$stepUpError"
    :minutes="$this->stepUpMinutes()" help="admin.step_up.help_access" testid="access-step-up" />
