<?php
namespace PHPSTORM_META {
    use App\Container;
    use App\Mailer;

    override(\App\Container::get(0), map([
        '' => '@',
        \App\MailerInterface::class => \App\Mailer::class,
        'imported' => Mailer::class,
        'pattern' => '\App\Mailer',
        'nullable' => '\App\Mailer|null',
        'only_named_here' => '\Composer\Autoload\ClassLoader|null',
        'missing' => \App\Missing::class,
    ]));
    override(Container::make(0), map(['mailer' => \App\Mailer::class]));
    override(\App\Container::union(0), map(['' => '@Interface|\App\Container']));
    override(\service(0), map(['' => \App\Mailer::class]));
}
