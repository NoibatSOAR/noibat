dofile('/usr/local/etc/snort/snort.lua')

-- 주소는 예시 값. 서버에 넣을 때 웹 서버 구역과 내부 서버 구역의 실제 대역으로 바꾼다.
-- VPN 대역은 의도적으로 제외 (외부 -> 내부 룰 적용)
HOME_NET = '[10.0.0.0/26,10.0.0.64/26,10.0.0.128/26,10.0.0.192/26]'
EXTERNAL_NET = '!$HOME_NET'
default_variables.nets.HOME_NET = HOME_NET
default_variables.nets.EXTERNAL_NET = EXTERNAL_NET

ips =
{
    enable_builtin_rules = true,
    variables = default_variables,
    include = '/usr/local/etc/snort/rules/local.rules',
}

alert_json =
{
    file = true,
    limit = 100,
    fields = 'seconds pkt_num proto pkt_gen pkt_len dir src_ap src_addr src_port dst_ap dst_addr dst_port icmp_type icmp_code vlan rule action msg class priority sid rev gid',
}

suppress =
{
    { gid = 112, sid = 1 },   -- arp_spoof unicast ARP request (정상 ARP 캐시 확인)
}

-- 116 비정상 TCP 플래그: 지금은 경보만 낸다(alert)
ips.states = [[
alert ( gid:116; sid:400; enable:yes; )
alert ( gid:116; sid:401; enable:yes; )
alert ( gid:116; sid:420; enable:yes; )
alert ( gid:116; sid:421; enable:yes; )
alert ( gid:116; sid:423; enable:yes; )
]]
