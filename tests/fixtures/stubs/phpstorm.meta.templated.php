<?php
namespace PHPSTORM_META {
    override(\makeObject(0), map(['' => '@']));
    override(\pickType(1), type(1));
    override(\pickElement(1), elementType(1));
    override(\ucfirst(0), map(['object' => \stdClass::class]));
    override(\nl2br(0), map(['object' => \stdClass::class]));
    override(\pickConditional(0), map(['object' => \stdClass::class, 'a' => \Foo::BAR]));
}
