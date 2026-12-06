<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use Illuminate\Support\Facades\Validator;
use Sunmingyang\FilamentKit\Forms\Components\IpAllowlistInput;
use Sunmingyang\FilamentKit\Forms\Components\LineListInput;

class LineListAndIpAllowlistInputTest extends TestCase
{
    public function test_line_list_input_parses_newlines_commas_semicolons_and_deduplicates(): void
    {
        $parsed = LineListInput::parse(" 1.1.1.1 \n2.2.2.2, 1.1.1.1; 3.3.3.3\r\n\n");

        $this->assertSame(['1.1.1.1', '2.2.2.2', '3.3.3.3'], $parsed);
        $this->assertSame(['a', 'b'], LineListInput::parse([' a ', '', 'b', 'a']));
        $this->assertSame([], LineListInput::parse(null));
    }

    public function test_ip_allowlist_validates_ipv4_ipv6_cidr_and_wildcard_rules(): void
    {
        $this->assertTrue(IpAllowlistInput::isValidEntry('10.0.0.1'));
        $this->assertTrue(IpAllowlistInput::isValidEntry('10.0.0.0/24'));
        $this->assertTrue(IpAllowlistInput::isValidEntry('2001:db8::/32'));
        $this->assertFalse(IpAllowlistInput::isValidEntry('999.1.1.1'));
        $this->assertFalse(IpAllowlistInput::isValidEntry('10.0.0.0/33'));
        $this->assertFalse(IpAllowlistInput::isValidEntry('2001:db8::/129'));

        // 默认不允许 *
        $strictInput = IpAllowlistInput::make('ips');
        $strictRule = $strictInput->getValidationRules();
        $this->assertTrue(Validator::make(['ips' => '*'], ['ips' => $strictRule])->fails());
        $this->assertFalse(Validator::make(['ips' => "1.1.1.1\n10.0.0.0/24"], ['ips' => $strictRule])->fails());

        // 开启 allowWildcard 后允许单独 *，但禁止与具体 IP 混用
        $wildcardInput = IpAllowlistInput::make('ips')->allowWildcard();
        $wildcardRule = $wildcardInput->getValidationRules();
        $this->assertFalse(Validator::make(['ips' => '*'], ['ips' => $wildcardRule])->fails());
        $this->assertTrue(Validator::make(['ips' => "*\n1.1.1.1"], ['ips' => $wildcardRule])->fails());
    }
}
