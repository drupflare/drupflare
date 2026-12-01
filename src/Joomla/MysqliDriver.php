<?php

// loaded through the class map when Joomla asks for its mysqli driver
class_alias(\Joomla\Database\Cfw\CfwDriver::class, 'Joomla\\Database\\Mysqli\\MysqliDriver');
