# frozen_string_literal: true

# FEER: opcja sali „Tryb Webinar” (glWebinar) — uczestnicy tylko słuchają, kamery tylko moderatorzy.
class FeerAddWebinarOption < ActiveRecord::Migration[7.0]
  def up
    option = MeetingOption.find_or_create_by!(name: 'glWebinar') { |o| o.default_value = 'false' }

    RoomsConfiguration.distinct.pluck(:provider).each do |provider|
      RoomsConfiguration.find_or_create_by!(meeting_option: option, provider:) { |c| c.value = 'optional' }
    end

    Room.where.not(id: RoomMeetingOption.where(meeting_option: option).select(:room_id)).find_each do |room|
      RoomMeetingOption.create!(room:, meeting_option: option, value: 'false')
    end
  end

  def down
    option = MeetingOption.find_by(name: 'glWebinar')
    return unless option

    RoomMeetingOption.where(meeting_option: option).delete_all
    RoomsConfiguration.where(meeting_option: option).delete_all
    option.destroy!
  end
end
