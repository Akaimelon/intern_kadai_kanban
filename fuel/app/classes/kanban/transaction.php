<?php
/**
 * トランザクションの開始・コミット・ロールバックの決まった形をまとめたクラス。
 *
 * カードの作成・編集・削除・移動で同じ形を使う。それぞれに写すと、1か所を直したときに残りとずれるため、ここだけに書く。
 */
namespace Kanban;

class Transaction
{
	/**
	 * $work を1つのトランザクションで行い、何か書いたときだけコミットする
	 *
	 * @param  callable $work  null か false を返すと、何も書かなかったとみなしてロールバックする
	 * @return mixed  $work の戻り値
	 */
	public static function run(callable $work)
	{
		\DB::start_transaction();
		try
		{
			$result = $work();
			$written = $result !== null && $result !== false;
			if ($written)
			{
				\DB::commit_transaction();
			}
		}
		// \Exception だけだと、PHP 7 の \Error（TypeError など）が起きたときにロールバックされず、
		// トランザクションが開いたまま残るため、両方の親の \Throwable で受ける
		catch (\Throwable $e)
		{
			// 第2引数を false にすると、自分が始めた段だけを戻す。テストのように外側でトランザクションを始めていても、
			// 外側まで巻き込んで戻さないため。第1引数は接続名なので、false を1つだけ渡すと接続が見つからず例外になる
			try
			{
				\DB::rollback_transaction(null, false);
			}
			// 接続が切れているときなどはロールバックも例外を出す。それを投げると元の $e（失敗の原因）が消えるため、
			// ログに残すだけにして $e を投げ直す。$e は投げ直せばエラーハンドラーがログに書くので、ここでは書かない
			catch (\Throwable $rollback_error)
			{
				\Log::error('ロールバックに失敗した: '.$rollback_error);
			}
			throw $e;
		}

		// 何も書かずに抜けるときの rollback を try の中で行うと、それが失敗したときに上の catch がもう一度 rollback し、
		// 二重に戻そうとするため、try の外で1回だけ行う
		if ( ! $written)
		{
			\DB::rollback_transaction(null, false);
		}

		return $result;
	}
}
