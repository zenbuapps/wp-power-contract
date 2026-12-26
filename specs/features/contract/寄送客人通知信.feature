@ignore @command
Feature: 寄送客人通知信

  簽約完成、審核通過、審核退回時，寄信通知簽約的客人。

  Rule: 前置（狀態）- 每封信可分別開關，只有全新安裝預設開啟

    Example: 既有網站升級後不會寄信給客人
      Given 網站從舊版升級，且管理員沒有開啟任何客人通知信
      When 客人簽署合約且管理員核准
      Then 不會寄信給客人

  Rule: 前置（狀態）- 收件人依序為本人訂單的帳單 email、登入帳號 email、模板 user_email 欄位

    Example: 無法證明訂單是自己的，不會寄給訂單主人
      Given 訪客帶著別人的訂單編號但沒有正確的訂單 key
      When 訪客簽署合約
      Then 不會寄信到該訂單的帳單 email

    Example: 找不到 email 時不寄信也不出錯
      Given 訪客簽署的模板沒有 user_email 欄位
      When 訪客簽署合約
      Then 合約建立成功
      And 不會寄信給客人

  Rule: 後置（狀態）- 每次狀態改變只寄一封，單筆與批次審核都適用

    Example: 重複核准不重寄
      Given 合約 #300 狀態為 "approved" 且已寄出通知
      When 管理員再次核准合約 #300
      Then 不會再寄信給客人

  Rule: 後置（狀態）- 公開表單觸發的寄信有頻率上限，超過時合約仍會建立

    Example: 同一信箱 24 小時內最多 5 份合約會寄信
      Given "wang@example.com" 在 24 小時內已簽署 5 份合約
      When 訪客再以 "wang@example.com" 簽署合約
      Then 合約建立成功
      And 該合約不會寄信給客人
