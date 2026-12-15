<?php
/**
 *
 * Precise Similar Topics
 *
 * @copyright (c) 2018 Matt Friedman
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace vse\similartopics\driver;

/**
 * This class handles similar topics queries for MySQLi dbms
 */
class mysqli implements driver_interface
{
	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var \phpbb\config\config|null */
	protected $config;

	/** @var string */
	protected $engine;

	/**
	 * Constructor
	 *
	 * @param \phpbb\db\driver\driver_interface $db
	 * @param \phpbb\config\config|null $config
	 */
	public function __construct(\phpbb\db\driver\driver_interface $db, \phpbb\config\config $config = null)
	{
		$this->db = $db;
		$this->config = $config;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_name()
	{
		return 'mysqli';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_type()
	{
		return 'mysql';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_query($topic_id, $topic_title, $length, $sensitivity)
	{
		$sql_time = ($length > 0) ? ' AND t.topic_time > (UNIX_TIMESTAMP() - ' . (int) $length . ')' : '';

		return array(
			'SELECT'	=> "f.forum_id, f.forum_name, t.*,
				MATCH (t.topic_title) AGAINST ('" . $this->db->sql_escape($topic_title) . "') AS score",

			'FROM'		=> array(
				TOPICS_TABLE	=> 't',
			),
			'LEFT_JOIN'	=> array(
				array(
					'FROM'	=>	array(FORUMS_TABLE	=> 'f'),
					'ON'	=> 'f.forum_id = t.forum_id',
				),
			),
			'WHERE'		=> "MATCH (t.topic_title) AGAINST ('" . $this->db->sql_escape($topic_title) . "') >= " . (float) $sensitivity . '
				AND t.topic_status <> ' . ITEM_MOVED . '
				AND t.topic_visibility = ' . ITEM_APPROVED . '
				AND t.topic_id <> ' . (int) $topic_id . $sql_time,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_ajax_query($topic_id, $topic_title, $length, $sensitivity)
	{
		return $this->get_query($topic_id, $topic_title, $length, $sensitivity);
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_supported()
	{
		return $this->is_mysql() && $this->supported_engine();
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_fulltext($column = 'topic_title', $table = TOPICS_TABLE)
	{
		return !empty($this->get_fulltext_indexes($column, $table));
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_fulltext_indexes($column = 'topic_title', $table = TOPICS_TABLE)
	{
		if (!$this->is_supported())
		{
			return array();
		}

		return $this->find_fulltext_indexes($this->get_table_indexes($table), $column);
	}

	/**
	 * Find indexes that cover exactly the requested column.
	 */
	protected function find_fulltext_indexes(array $table_indexes, $column)
	{
		$indexes = array();
		$fulltext_indexes = array();

		foreach ($table_indexes as $row)
		{
			// Older MySQL versions didn't use Index_type, so fallback to Comment
			$index_type = isset($row['Index_type']) ? $row['Index_type'] : $row['Comment'];

			if ($index_type === 'FULLTEXT')
			{
				$index_columns = isset($fulltext_indexes[$row['Key_name']]) ? $fulltext_indexes[$row['Key_name']] : array();
				$sequence = isset($row['Seq_in_index']) ? (int) $row['Seq_in_index'] : count($index_columns) + 1;
				$fulltext_indexes[$row['Key_name']][$sequence] = $row['Column_name'];
			}
		}

		foreach ($fulltext_indexes as $index_name => $columns)
		{
			ksort($columns);
			if (array_values($columns) === array($column))
			{
				$indexes[] = $index_name;
			}
		}

		return $indexes;
	}

	/**
	 * Read index metadata, including names already used by non-FULLTEXT indexes.
	 */
	protected function get_table_indexes($table)
	{
		$result = $this->db->sql_query('SHOW INDEX FROM ' . $this->quote_identifier($table));
		$indexes = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$indexes[] = $row;
		}
		$this->db->sql_freeresult($result);

		return $indexes;
	}

	/**
	 * {@inheritdoc}
	 */
	public function create_fulltext_index($column = 'topic_title', $table = TOPICS_TABLE)
	{
		if (!$this->is_supported())
		{
			return;
		}

		$table_indexes = $this->get_table_indexes($table);
		if ($this->find_fulltext_indexes($table_indexes, $column))
		{
			return;
		}

		$used_names = array_column($table_indexes, 'Key_name');
		$used_names = array_map('strtolower', $used_names);
		$base_name = 'pst_' . substr($column, 0, 50);
		$index_name = $base_name;
		for ($suffix = 2; in_array(strtolower($index_name), $used_names, true); $suffix++)
		{
			$index_name = $base_name . '_' . $suffix;
		}

		$sql = 'ALTER TABLE ' . $this->quote_identifier($table) .
			' ADD FULLTEXT INDEX ' . $this->quote_identifier($index_name) .
			' (' . $this->quote_identifier($column) . ')';
		if ($this->db->sql_query($sql) !== false && $this->config !== null)
		{
			$this->config->set(self::OWNED_INDEX_CONFIG, $index_name);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function drop_owned_fulltext_index($column = 'topic_title', $table = TOPICS_TABLE)
	{
		if ($this->config === null || !$this->config->offsetExists(self::OWNED_INDEX_CONFIG))
		{
			return;
		}

		$owned_index = $this->config[self::OWNED_INDEX_CONFIG];
		// Older releases stored the column name even when MariaDB assigned a different index name.
		if ($owned_index !== $column && in_array($owned_index, $this->get_fulltext_indexes($column, $table), true))
		{
			$this->db->sql_query('ALTER TABLE ' . $this->quote_identifier($table) .
				' DROP INDEX ' . $this->quote_identifier($owned_index));
		}

		$this->config->delete(self::OWNED_INDEX_CONFIG);
	}

	/**
	 * Quote a MySQL identifier.
	 *
	 * @param string $identifier Identifier
	 * @return string
	 */
	protected function quote_identifier($identifier)
	{
		return '`' . str_replace('`', '``', $identifier) . '`';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_engine()
	{
		return $this->engine !== null ? $this->engine : $this->set_engine();
	}

	/**
	 * Set the database storage engine name
	 *
	 * @access protected
	 * @return string The storage engine name
	 */
	protected function set_engine()
	{
		$this->engine = '';

		if ($this->is_mysql())
		{
			$info = $this->get_table_info();

			// Modern MySQL uses 'Engine', but older may still use 'Type'
			foreach (array('Engine', 'Type') as $name)
			{
				if (isset($info[$name]))
				{
					$this->engine = strtolower($info[$name]);
					break;
				}
			}
		}

		return $this->engine;
	}

	/**
	 * Get topics table information
	 *
	 * @access protected
	 * @param string $table Name of the table
	 * @return mixed Array with the table info, false if the table does not exist
	 */
	protected function get_table_info($table = TOPICS_TABLE)
	{
		$pattern = addcslashes($table, '\\_%');
		$result = $this->db->sql_query("SHOW TABLE STATUS LIKE '" . $this->db->sql_escape($pattern) . "'");
		$info = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $info;
	}

	/**
	 * Check if the database is using MySQL
	 *
	 * @access public
	 * @return bool True if is mysql, false otherwise
	 */
	protected function is_mysql()
	{
		return strpos($this->db->get_sql_layer(), 'mysql') === 0;
	}

	/**
	 * {@inheritdoc}
	 */
	public function has_stopword_support()
	{
		return true;
	}

	/**
	 * Check if the database engine is supported.
	 * FULLTEXT is supported on MyISAM, MariaDB Aria, and InnoDB as of MySQL 5.6.4.
	 *
	 * @return bool True if supported, false otherwise
	 */
	protected function supported_engine()
	{
		if (in_array($this->get_engine(), array('myisam', 'aria'), true))
		{
			return true;
		}

		if ($this->get_engine() === 'innodb')
		{
			return phpbb_version_compare($this->db->sql_server_info(true), '5.6.4', '>=');
		}

		return false;
	}
}
