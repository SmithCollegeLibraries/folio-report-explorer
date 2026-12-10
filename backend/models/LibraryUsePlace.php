<?php

namespace app\models;

use yii\db\ActiveRecord;

class LibraryUsePlace extends ActiveRecord
{
    public static function tableName()
    {
        return 'library_use_places';
    }
}
