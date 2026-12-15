<?php
class Controller_Api_Cards extends Controller_Api_Base
{
	/**
	 * @param string $board_id
	 */
	public function get_index($board_id)
	{
		$this->ensure_board_accessible($board_id);

		// 配列のまま返すと、0件のとき Controller_Rest が 204（本文なし）にするため、cards に包む
		return $this->response(array(
			'cards' => array_map(array($this, 'to_json'), Model_Card::find_by_board($board_id, Guard::user_id())),
		));
	}

	/**
	 * @param string $board_id
	 */
	public function post_index($board_id)
	{
		$this->ensure_board_accessible($board_id);

		$val = $this->card_validation();
		$val->add('status_id', '選考ステージ')
			->add_rule('required')
			->add_rule('valid_string', array('numeric'));
		$val->set_message('valid_string', ':labelが正しくありません。画面を再読み込みしてください');

		if ( ! $val->run($this->json_strings(array('title', 'memo', 'status_id'))))
		{
			throw new HttpJsonException(422, implode("\n", $val->error_message()));
		}

		$status_id = (int) $val->validated('status_id');
		if ( ! Model_Status::exists($status_id))
		{
			throw new HttpJsonException(422, '選考ステージが正しくありません。画面を再読み込みしてください');
		}

		$id = Model_Card::create($board_id, Guard::user_id(), $status_id, $val->validated('title'), $this->validated_memo($val));
		if ($id === null)
		{
			throw $this->board_not_found();
		}

		// 画面に更新日時を出すため、DBに入った updated_at ごと返す
		return $this->response(array('card' => $this->found_card_json($id), 'board' => $this->found_board_json($board_id)), 201);
	}

	/**
	 * @param string $id
	 */
	public function put_item($id)
	{
		$card = $this->ensure_card_accessible($id);

		$val = $this->card_validation();
		if ( ! $val->run($this->json_strings(array('title', 'memo'))))
		{
			throw new HttpJsonException(422, implode("\n", $val->error_message()));
		}

		if ( ! Model_Card::update($id, Guard::user_id(), $val->validated('title'), $this->validated_memo($val)))
		{
			throw $this->card_not_found();
		}

		return $this->response(array('card' => $this->found_card_json($id), 'board' => $this->found_board_json($card['board_id'])));
	}

	/**
	 * @param string $id
	 */
	public function put_move($id)
	{
		$card = $this->ensure_card_accessible($id);

		$val = \Validation::forge();
		$val->add('status_id', '選考ステージ')
			->add_rule('required')
			->add_rule('valid_string', array('numeric'));
		$val->add('sort_order', '移動先の位置')
			->add_rule('required')
			->add_rule('valid_string', array('numeric'));
		// どちらも利用者が入力する値ではなく、画面が自動で送る値。おかしな値が届くのは画面が古いときなので、再読み込みを促す
		$val->set_message('required', ':labelが正しくありません。画面を再読み込みしてください');
		$val->set_message('valid_string', ':labelが正しくありません。画面を再読み込みしてください');

		if ( ! $val->run($this->json_strings(array('status_id', 'sort_order'))))
		{
			throw new HttpJsonException(422, implode("\n", $val->error_message()));
		}

		$status_id = (int) $val->validated('status_id');
		if ( ! Model_Status::exists($status_id))
		{
			throw new HttpJsonException(422, '選考ステージが正しくありません。画面を再読み込みしてください');
		}

		if ( ! \Kanban\CardMover::move($card, $status_id, (int) $val->validated('sort_order')))
		{
			throw $this->card_not_found();
		}

		return $this->response(array('card' => $this->found_card_json($id), 'board' => $this->found_board_json($card['board_id'])));
	}

	/**
	 * @param string $id
	 */
	public function delete_item($id)
	{
		$card = $this->ensure_card_accessible($id);
		if ( ! Model_Card::delete($id, Guard::user_id()))
		{
			throw $this->card_not_found();
		}

		// 削除でもボードの更新日時が変わり、画面の見出しに出すため、204（本文なし）にせずに返す
		return $this->response(array('board' => $this->found_board_json($card['board_id'])));
	}

	/**
	 * 作成と編集で、応募者名とメモの決まりを同じにするため1か所にまとめる
	 *
	 * @return \Validation
	 */
	protected function card_validation()
	{
		$val = \Validation::forge();
		$val->add('title', '応募者名')
			->add_rule('trim')
			->add_rule('required')
			->add_rule('max_length', Model_Card::TITLE_MAX_LENGTH);
		$val->add('memo', 'メモ')
			->add_rule('trim')
			->add_rule('max_length', Model_Card::MEMO_MAX_LENGTH);

		return $val;
	}

	/**
	 * メモは任意なので、空欄は「メモなし」として NULL で保存する
	 *
	 * @param  \Validation $val  run() が通ったもの
	 * @return string|null
	 */
	protected function validated_memo(\Validation $val)
	{
		return $val->validated('memo') === '' ? null : $val->validated('memo');
	}

	/**
	 * 存在しないカードと他人のカードを区別せず404にするのは、ボードと同じく、そのIDがあること自体を知らせないため
	 *
	 * @param  string $id
	 * @return array  見つかったカード
	 * @throws HttpJsonException
	 */
	protected function ensure_card_accessible($id)
	{
		$card = Model_Card::find($id, Guard::user_id());
		if ( ! $card)
		{
			throw $this->card_not_found();
		}

		return $card;
	}

	/**
	 * 確かめた後、操作の途中で別のタブから削除された場合も、確かめたときと同じ404にするため1か所にまとめる
	 *
	 * @return HttpJsonException
	 */
	protected function card_not_found()
	{
		return new HttpJsonException(404, 'カードが見つかりません。画面を再読み込みしてください');
	}

	/**
	 * 操作の後に読み直したカードを返す。操作の直後に別のタブで削除されていたら404。
	 * ボードが削除されたときもカードは一緒に消える（CASCADE）ので、ここで404になる。書き込みが済んでいても404にする理由は found_board_json() の説明
	 *
	 * @param  int $id
	 * @return array
	 * @throws HttpJsonException
	 */
	protected function found_card_json($id)
	{
		$card = Model_Card::find($id, Guard::user_id());
		if ( ! $card)
		{
			throw $this->card_not_found();
		}

		return $this->to_json($card);
	}

	/**
	 * カードの操作でボードの更新日時も変わるので、画面の見出しにブラウザの時計ではなくDBの値を出せるよう、操作の後に読み直して返す。
	 * 操作の直後に別のタブでボードが削除されていたら404。
	 * 書き込みは済んでいるのに404になる（移動ではカードが元の列に戻って見える）が、受け入れる。
	 * 起きるのは書き込みから読み直しまでのとても短い間だけで、ボードごと消えているので画面はどのみち古いため
	 *
	 * @param  int $board_id
	 * @return array  updated_at
	 * @throws HttpJsonException
	 */
	protected function found_board_json($board_id)
	{
		$board = Model_Board::find($board_id, Guard::user_id());
		if ( ! $board)
		{
			throw $this->board_not_found();
		}

		return array('updated_at' => $board['updated_at']);
	}

	/**
	 * DBの値は文字列で返ってくるので、JSで数として扱えるように型を揃える
	 *
	 * @param  array $card
	 * @return array
	 */
	protected function to_json(array $card)
	{
		return array(
			'id'         => (int) $card['id'],
			'status_id'  => (int) $card['status_id'],
			'title'      => $card['title'],
			'memo'       => $card['memo'],
			'created_at' => $card['created_at'],
			'updated_at' => $card['updated_at'],
		);
	}
}
