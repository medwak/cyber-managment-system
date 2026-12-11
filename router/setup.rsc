# MikroTik RouterOS v7. READ AND EDIT BEFORE IMPORTING, and test on a spare router or after a backup.
# Assumes: ether1 = internet, ether2 = management (10.0.10.0/24), ether3 = client PCs (10.0.20.0/24),
# ether4 = guest Wi-Fi (10.0.30.0/24). Those ports must not be members of an existing bridge.
# Server = 10.0.10.2. Assumes internet access and NAT already work on this router.

/ip address
add address=10.0.10.1/24 interface=ether2
add address=10.0.20.1/24 interface=ether3
add address=10.0.30.1/24 interface=ether4

/ip pool
add name=pool-clients ranges=10.0.20.100-10.0.20.199
add name=pool-guest ranges=10.0.30.10-10.0.30.250
/ip dhcp-server
add name=dhcp-clients interface=ether3 address-pool=pool-clients
add name=dhcp-guest interface=ether4 address-pool=pool-guest
/ip dhcp-server network
add address=10.0.20.0/24 gateway=10.0.20.1 dns-server=10.0.20.1
add address=10.0.30.0/24 gateway=10.0.30.1 dns-server=10.0.30.1
/ip dns set allow-remote-requests=yes
# Add one static lease per PC, matching what you enter under Settings, e.g.:
# /ip dhcp-server lease add server=dhcp-clients mac-address=AA:BB:CC:DD:EE:01 address=10.0.20.11

# FastTrack bypasses queues and these rules, so disable it.
/ip firewall filter disable [find action=fasttrack-connection]

# These must sit ABOVE any general accept rules in the forward chain, in this order.
/ip firewall filter
add chain=forward src-address=10.0.20.0/24 dst-address=10.0.10.2 protocol=tcp dst-port=443 action=accept comment="cyber: PCs to server"
add chain=forward src-address=10.0.20.0/24 dst-address=10.0.10.0/24 action=drop comment="cyber: no other management access"
add chain=forward src-address=10.0.20.0/24 src-address-list=!allowed action=drop comment="cyber: no session, no internet"
add chain=forward src-address=10.0.30.0/24 dst-address=10.0.10.0/24 action=drop comment="cyber: isolate guests"
add chain=forward src-address=10.0.30.0/24 dst-address=10.0.20.0/24 action=drop comment="cyber: isolate guests"
# Move them to the top:
/ip firewall filter move [find comment~"^cyber:"] destination=0

# HTTPS REST API, reachable from the server only. Export router-cert and copy it to the server.
/certificate add name=router-cert common-name=10.0.10.1 subject-alt-name=IP:10.0.10.1 key-usage=digital-signature,key-encipherment,tls-server,key-cert-sign,crl-sign days-valid=3650
/certificate sign router-cert
/ip service set www-ssl certificate=router-cert disabled=no address=10.0.10.2/32
/certificate export-certificate router-cert type=pem

/user group add name=cyberapi-group policy=read,write,test,rest-api,api
/user add name=cyberapi group=cyberapi-group password="CHANGE_ME" address=10.0.10.2/32

# Guest Wi-Fi vouchers are not managed by the app. Set up with: /ip hotspot setup  (choose ether4)
