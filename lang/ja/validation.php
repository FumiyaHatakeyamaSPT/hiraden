<?php

return [
    'required' => ':attributeを入力してください。', 'present' => ':attributeを指定してください。', 'numeric' => ':attributeは数値で入力してください。',
    'integer' => ':attributeは整数で入力してください。', 'string' => ':attributeの入力形式を確認してください。', 'array' => ':attributeの項目を確認してください。',
    'digits' => ':attributeは:digits桁で入力してください。', 'email' => 'メールアドレスの形式を確認してください。',
    'regex' => ':attributeの書式を確認してください。', 'unique' => 'この:attributeは既に使用されています。',
    'in' => ':attributeの選択肢を確認してください。', 'date_format' => ':attributeは指定の日付・時刻の形式で入力してください。',
    'min' => ['string' => ':attributeは:min文字以上で入力してください。', 'numeric' => ':attributeは:min以上にしてください。', 'array' => '少なくとも:min件を選択してください。'],
    'max' => ['string' => ':attributeは:max文字以内で入力してください。', 'numeric' => ':attributeは:max以下にしてください。', 'array' => ':attributeは:max件までです。'],
    'attributes' => ['login_id' => 'ログインID', 'password' => 'パスワード', 'code' => '確認コード', 'email' => 'メールアドレス', 'name' => '名称', 'date' => '日付', 'fields' => '点検項目', 'settings' => '顧客設定', 'lines' => '明細'],
];
