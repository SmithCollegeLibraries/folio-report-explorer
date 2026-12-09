<?php

namespace app\models;

use yii\db\ActiveRecord;

class LibraryUseImport extends ActiveRecord
{
    public static function tableName()
    {
        return 'library_use_imports';
    }
}
