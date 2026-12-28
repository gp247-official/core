<?php
namespace GP247\Core\Controllers;

use GP247\Core\Controllers\RootAdminController;
use GP247\Core\Models\AdminNotice;
class AdminNoticeController extends RootAdminController
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * [markRead description]
     *
     * @return  [type]  [return description]
     */
    public function markRead() {

        (new AdminNotice)->where('admin_id', admin()->user()->id)
        ->update(['status' => 1]);
        return redirect()->back();
    }

    /**
     * Mark a notice read and open the record it is about, or the list of notices when the
     * record has no screen this account may open.
     *
     * @param string $type
     * @param string $typeId
     * @return \Illuminate\Http\RedirectResponse
     *
     * @aidlc-story US-admin-shell-notice-right-people
     */
    public function url(string $type, string $typeId) {
        (new AdminNotice)
        ->where('admin_id', admin()->user()->id)
        ->where('type', $type)
        ->where('type_id', $typeId)
        ->update(['status' => 1]);

        return redirect(\GP247\Core\AdminShell\Support\NoticeTypes::url($type, $typeId) ?? gp247_route_admin('admin_notice.index'));
    }
}
