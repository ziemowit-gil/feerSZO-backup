# FEER: własne słowo jako kod dostępu do sali Greenlight.
# Uruchamiane w Dockerfile; przerywa build, gdy upstream zmienił patchowany kod.

def patch(path, from, to)
  src = File.read(path)
  abort "patch-backend: nie znaleziono wzorca w #{path}:\n#{from}" unless src.include?(from)
  File.write(path, src.sub(from, to))
end

settings = 'app/controllers/api/v1/room_settings_controller.rb'

patch settings,
      "        value = infer_access_code(value:) if is_access_code # Handling access code update.\n",
      <<~RUBY.gsub(/^/, '        ')
        value = infer_access_code(value:) if is_access_code # Handling access code update.
        return render_error status: :bad_request if value.nil?
      RUBY

patch settings,
      "        value == 'false' ? '' : generate_code\n",
      <<~RUBY.gsub(/^/, '        ')
        return '' if value == 'false'
        return generate_code if value == 'true'

        custom = value.strip
        custom.match?(/\\A[\\p{L}\\p{N}_-]{4,32}\\z/) ? custom : nil
      RUBY

patch 'app/controllers/api/v1/meetings_controller.rb',
      "        access_code.present? && params[:access_code].present? && access_code == params[:access_code]\n",
      "        access_code.present? && params[:access_code].present? && access_code.to_s.strip.casecmp?(params[:access_code].to_s.strip)\n"

puts 'patch-backend: OK'
