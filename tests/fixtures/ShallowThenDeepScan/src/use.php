<?php

echo "<a href='" . (new \ShallowThenDeep\Model())->render((string) filter_input(INPUT_GET, 'x')) . "'>";
