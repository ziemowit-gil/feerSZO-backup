# Sale w Greenlight dla pokoi grup TI z SZO (lista z: php cli/tiBbbRooms.php --json).
# Sala dostaje meeting_id pokoju z SZO, więc Greenlight i SZO wpuszczają do tego samego spotkania BBB
# (BBB 4 wpuszcza po roli, hasła z /create nie przeszkadzają). Kto pierwszy uruchomi spotkanie, ten ustala jego
# parametry: start z SZO = nazwa z SZO i wtyczka FeerLekcja; start z Greenlighta = bez danych SZO dla wtyczki.
# Nowa sala: właściciel OWNER_EMAIL, kod dostępu dla uczestników = losowa pora roku + rok założenia grupy (np. zima2026).
# Istniejąca sala (ten sam meeting_id): zmienia się tylko nazwa, kod zostaje.
#
#   ssh mydevil 'cd ~/feerSZO && APP_URL=https://szo.feer.org.pl php cli/tiBbbRooms.php --json' > rooms.json
#   scp rooms.json docker/bbb/greenlight-szo-rooms.rb vps:
#   ssh vps 'sudo docker cp rooms.json greenlight-v3:/tmp/ && sudo docker cp greenlight-szo-rooms.rb greenlight-v3:/tmp/ &&
#            sudo docker exec -e OWNER_EMAIL=… greenlight-v3 bundle exec rails runner /tmp/greenlight-szo-rooms.rb /tmp/rooms.json'
require 'json'

SEASONS = %w[wiosna lato jesien zima].freeze
owner = User.find_by!(email: ENV.fetch('OWNER_EMAIL'))
code_option = MeetingOption.find_by!(name: 'glViewerAccessCode')

JSON.parse(File.read(ARGV.fetch(0))).each do |r|
  name = r.fetch('name').to_s.strip[0, 255]
  meeting_id = r.fetch('meeting_id').to_s
  next if meeting_id.empty? || name.empty?

  room = Room.find_by(meeting_id:)
  if room
    room.update!(name:) if room.name != name
    puts "istnieje  #{room.friendly_id}  #{name}"
    next
  end

  room = Room.create!(name:, user: owner)
  room.update_column(:meeting_id, meeting_id)
  code = "#{SEASONS.sample}#{r.fetch('year')}"
  RoomMeetingOption.find_or_initialize_by(room:, meeting_option: code_option).update!(value: code)
  puts "założona  #{room.friendly_id}  #{name}  kod: #{code}"
end
