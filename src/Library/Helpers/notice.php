<?php
if (!function_exists('gp247_notice_add')) {
    /**
     * [gp247_notice_add description]
     *
     * @param   string  $type     [$type description]
     * @param   string  $typeId   [$typeId description]
     * @param   string  $content  [$content description]
     * @param   [type]  $adminId  [$adminId description]
     * @param   [type]  $creator  [$creator description]
     *
     * @return  [type]            [return description]
     */
    function gp247_notice_add(string $type, string $typeId = '', string $content = '', $adminId = null, $creator = null)
    {
        $modelNotice = new GP247\Core\Models\AdminNotice;
        if ($adminId) {
            $listAdmin = is_array($adminId)? $adminId: [$adminId];
        } else {
            $listAdmin = gp247_notice_get_admin($type, $typeId);
        }
        if ($creator) {
            $admin_created = $creator;
        } else {
            $admin_created = admin()->user()->id ?? 0;
        }
        if (count($listAdmin)) {
            foreach ($listAdmin as $key => $admin) {
                $modelNotice->create(
                    [
                        'type' => $type,
                        'type_id' => $typeId,
                        'admin_id' => $admin,
                        'admin_created' => $admin_created,
                        'content' => $content
                    ]
                );
            }
        }

    }

    /**
     * Ids of the accounts that get a notice (AdminShell\Support\NoticeTypes). A site may
     * decide itself with gp247_notice_custom_get_admin($type, $typeId).
     *
     * @param string $type
     * @param string $typeId Record the notice is about.
     * @return array<int, string>
     *
     * @aidlc-story US-admin-shell-notice-right-people
     */
    if (!function_exists('gp247_notice_get_admin')) {
        function gp247_notice_get_admin(string $type = "", string $typeId = "")
        {
            if (function_exists('gp247_notice_custom_get_admin')) {
                return gp247_notice_custom_get_admin($type, $typeId);
            }

            return \GP247\Core\AdminShell\Support\NoticeTypes::recipients($type, $typeId);
        }
    }

}
