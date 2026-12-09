<?php

namespace app\models;

use yii\db\ActiveRecord;

class LibraryUseCount extends ActiveRecord
{
    public static function tableName()
    {
        return 'library_use_counts';
    }
}
