<?php

namespace app\models;

use yii\db\ActiveRecord;

class LibraryUseSyncSetting extends ActiveRecord
{
    public static function tableName()
    {
        return 'library_use_sync_settings';
    }
}
